<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

final class PlanService
{
    public function __construct(private readonly PDO $pdo) {}

    public function create(array $input, string $administratorId): int
    {
        $name = trim((string)($input['plan_name'] ?? ''));
        $code = strtolower(trim((string)($input['plan_code'] ?? '')));
        if ($name === '' || mb_strlen($name) > 190 || !preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $code) || trim($administratorId) === '') {
            throw new DomainException('Plan name, administrator and a valid plan code are required.');
        }
        $validated = PlanValidator::validate($input);
        $destinations = json_encode($validated['included_destinations'], JSON_THROW_ON_ERROR);

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                "INSERT INTO tomfmc_plans
                    (plan_code, plan_name, plan_type, version, price_pence, billing_interval,
                     included_minutes, included_destinations, unlimited_destinations,
                     overage_rate_pence_per_minute, billing_increment_seconds,
                     connection_fee_pence, status, created_at, updated_at)
                 VALUES (:code, :name, :type, 1, :price, 'monthly', :minutes, :destinations,
                         :unlimited, :overage, :increment, :connection_fee, 'draft',
                         UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $query->execute([
                ':code' => $code, ':name' => $name, ':type' => $validated['plan_type'],
                ':price' => $validated['price_pence'], ':minutes' => $validated['included_minutes'],
                ':destinations' => $destinations,
                ':unlimited' => $validated['plan_type'] === 'unlimited' ? $destinations : null,
                ':overage' => $validated['overage_rate_pence_per_minute'],
                ':increment' => $validated['billing_increment_seconds'],
                ':connection_fee' => $validated['connection_fee_pence'],
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->audit($administratorId, 'plan_created', $id, $code . ' v1');
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** Create a new draft version; published plan versions are never edited in place. */
    public function createRevision(int $planId, array $changes, string $administratorId): int
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT * FROM tomfmc_plans WHERE id = :id FOR UPDATE');
            $query->execute([':id' => $planId]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
            if (!$current) throw new DomainException('Plan not found.');
            $latestQuery = $this->pdo->prepare('SELECT id FROM tomfmc_plans WHERE plan_code = :code ORDER BY version DESC LIMIT 1 FOR UPDATE');
            $latestQuery->execute([':code' => $current['plan_code']]);
            if ((int)$latestQuery->fetchColumn() !== $planId) {
                throw new DomainException('Only the latest package version can be revised.');
            }

            $payload = [
                'plan_type' => $changes['plan_type'] ?? $current['plan_type'],
                'price_pence' => $changes['price_pence'] ?? $current['price_pence'],
                'included_minutes' => $changes['included_minutes'] ?? $current['included_minutes'],
                'included_destinations' => $changes['included_destinations'] ?? json_decode((string)$current['included_destinations'], true),
                'billing_increment_seconds' => $changes['billing_increment_seconds'] ?? $current['billing_increment_seconds'],
                'overage_rate_pence_per_minute' => $changes['overage_rate_pence_per_minute'] ?? $current['overage_rate_pence_per_minute'],
                'connection_fee_pence' => $changes['connection_fee_pence'] ?? $current['connection_fee_pence'],
            ];
            $valid = PlanValidator::validate($payload);
            $version = (int)$current['version'] + 1;
            $insert = $this->pdo->prepare(
                "INSERT INTO tomfmc_plans
                    (plan_code, plan_name, plan_type, version, price_pence, billing_interval,
                     included_minutes, included_destinations, unlimited_destinations,
                     overage_rate_pence_per_minute, billing_increment_seconds,
                     connection_fee_pence, status, created_at, updated_at)
                 VALUES (:code, :name, :type, :version, :price, 'monthly', :minutes, :destinations,
                         :unlimited, :overage, :increment, :connection_fee, 'draft',
                         UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $destinations = json_encode($valid['included_destinations'], JSON_THROW_ON_ERROR);
            $insert->execute([
                ':code' => $current['plan_code'], ':name' => $changes['plan_name'] ?? $current['plan_name'],
                ':type' => $valid['plan_type'], ':version' => $version, ':price' => $valid['price_pence'],
                ':minutes' => $valid['included_minutes'], ':destinations' => $destinations,
                ':unlimited' => $valid['plan_type'] === 'unlimited' ? $destinations : null,
                ':overage' => $valid['overage_rate_pence_per_minute'],
                ':increment' => $valid['billing_increment_seconds'],
                ':connection_fee' => $valid['connection_fee_pence'],
            ]);
            $newId = (int)$this->pdo->lastInsertId();
            $this->audit($administratorId, 'plan_revision_created', $newId, $current['plan_code'] . ' v' . $version);
            $this->pdo->commit();
            return $newId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function setStatus(int $planId, string $status, string $administratorId): void
    {
        if (!in_array($status, ['active', 'retired'], true) || trim($administratorId) === '') {
            throw new DomainException('Invalid plan status or administrator.');
        }
        $this->pdo->beginTransaction();
        try {
            $lookup = $this->pdo->prepare('SELECT plan_code, status FROM tomfmc_plans WHERE id = :id FOR UPDATE');
            $lookup->execute([':id' => $planId]);
            $plan = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$plan || !in_array($plan['status'], ['draft', 'active'], true)) {
                throw new DomainException('Plan could not be changed.');
            }

            if ($status === 'active') {
                $retire = $this->pdo->prepare("UPDATE tomfmc_plans SET status = 'retired', updated_at = UTC_TIMESTAMP() WHERE plan_code = :code AND status = 'active' AND id <> :id");
                $retire->execute([':code' => $plan['plan_code'], ':id' => $planId]);
            }
            $query = $this->pdo->prepare('UPDATE tomfmc_plans SET status = :status, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $query->execute([':status' => $status, ':id' => $planId]);
            $this->audit($administratorId, 'plan_status_changed', $planId, $status);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function audit(string $actor, string $action, int $id, string $details): void
    {
        $q = $this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at) VALUES (:actor, :action, \'plan\', :id, :details, UTC_TIMESTAMP())');
        $q->execute([':actor' => $actor, ':action' => $action, ':id' => (string)$id, ':details' => $details]);
    }
}
