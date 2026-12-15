<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

final class SubscriptionService
{
    public function __construct(private readonly PDO $pdo) {}

    public function create(int $accountId, int $planId, string $startDate, string $administratorId): int
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
        if (!$start || $start->format('Y-m-d') !== $startDate || trim($administratorId) === '') {
            throw new DomainException('A valid start date and administrator are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $accountQuery = $this->pdo->prepare("SELECT id, account_type, status FROM tomfmc_accounts WHERE id = :id FOR UPDATE");
            $accountQuery->execute([':id' => $accountId]);
            $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['status'] !== 'active' || $account['account_type'] !== 'contract') {
                throw new DomainException('An active contract account is required.');
            }

            $existingSub = $this->pdo->prepare("SELECT id FROM tomfmc_subscriptions WHERE account_id = :account AND status IN ('active','pending_payment') FOR UPDATE");
            $existingSub->execute([':account' => $accountId]);
            if ($existingSub->fetch(PDO::FETCH_ASSOC)) {
                throw new DomainException('This contract account already has an active or pending subscription.');
            }

            $planQuery = $this->pdo->prepare("SELECT id FROM tomfmc_plans WHERE id = :id AND status = 'active'");
            $planQuery->execute([':id' => $planId]);
            if (!$planQuery->fetch(PDO::FETCH_ASSOC)) throw new DomainException('An active plan is required.');

            $nextPeriodStart = $this->nextMonth($start);
            $end = $nextPeriodStart->modify('-1 day');
            $insert = $this->pdo->prepare(
                "INSERT INTO tomfmc_subscriptions
                    (account_id, plan_id, status, period_start, period_end, next_billing_date, created_at, updated_at)
                 VALUES (:account, :plan, 'pending_payment', :start, :end, :next, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $insert->execute([
                ':account' => $accountId, ':plan' => $planId, ':start' => $start->format('Y-m-d'),
                ':end' => $end->format('Y-m-d'), ':next' => $nextPeriodStart->format('Y-m-d'),
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->audit($administratorId, 'subscription_created', $id, 'Plan ' . $planId . ' from ' . $startDate);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function activateAfterManualCollection(int $subscriptionId, string $administratorId): void
    {
        $query = $this->pdo->prepare(
            "UPDATE tomfmc_subscriptions
                SET status = 'active', updated_at = UTC_TIMESTAMP()
              WHERE id = :id AND status = 'pending_payment'"
        );
        $query->execute([':id' => $subscriptionId]);
        if ($query->rowCount() !== 1) throw new DomainException('Subscription is not awaiting its first payment.');
        $this->audit($administratorId, 'subscription_activated', $subscriptionId, 'Manual collection confirmed by administrator');
    }

    /** Advance a paid subscription into a pending renewal period; never silently collect money. */
    public function prepareRenewal(int $subscriptionId, string $administratorId): array
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT * FROM tomfmc_subscriptions WHERE id = :id FOR UPDATE');
            $query->execute([':id' => $subscriptionId]);
            $sub = $query->fetch(PDO::FETCH_ASSOC);
            if (!$sub || $sub['status'] !== 'active') throw new DomainException('Only active subscriptions can be renewed.');

            if (empty($sub['next_billing_date'])) throw new DomainException('Subscription has no scheduled renewal date.');
            $nextStart = new \DateTimeImmutable($sub['next_billing_date']);
            $today = new \DateTimeImmutable('today');
            if ($today < $nextStart) throw new DomainException('The renewal date has not arrived yet.');
            $followingStart = $this->nextMonth($nextStart);
            $nextEnd = $followingStart->modify('-1 day');
            $update = $this->pdo->prepare(
                "UPDATE tomfmc_subscriptions
                    SET status = 'pending_payment', period_start = :start, period_end = :end,
                        next_billing_date = :next, updated_at = UTC_TIMESTAMP()
                  WHERE id = :id AND status = 'active'"
            );
            $update->execute([
                ':start' => $nextStart->format('Y-m-d'), ':end' => $nextEnd->format('Y-m-d'),
                ':next' => $followingStart->format('Y-m-d'), ':id' => $subscriptionId,
            ]);
            $this->audit($administratorId, 'subscription_renewal_prepared', $subscriptionId, 'Awaiting manual monthly collection');
            $this->pdo->commit();
            return ['period_start' => $nextStart->format('Y-m-d'), 'period_end' => $nextEnd->format('Y-m-d')];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function cancel(int $subscriptionId, string $administratorId): void
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare("UPDATE tomfmc_subscriptions SET status = 'cancelled', updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('active', 'pending_payment')");
            $query->execute([':id' => $subscriptionId]);
            if ($query->rowCount() !== 1) throw new DomainException('Subscription cannot be cancelled in its current state.');
            $this->audit($administratorId, 'subscription_cancelled', $subscriptionId, 'Cancelled by administrator');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function nextMonth(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $firstNextMonth = $date->modify('first day of next month');
        $day = min((int)$date->format('d'), (int)$firstNextMonth->format('t'));
        return $firstNextMonth->setDate(
            (int)$firstNextMonth->format('Y'),
            (int)$firstNextMonth->format('m'),
            $day
        );
    }

    private function audit(string $actor, string $action, int $id, string $details): void
    {
        $q = $this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id, action, entity_type, entity_id, details, created_at) VALUES (:actor, :action, \'subscription\', :id, :details, UTC_TIMESTAMP())');
        $q->execute([':actor' => $actor, ':action' => $action, ':id' => (string)$id, ':details' => $details]);
    }
}
