<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

/**
 * Transactional call gate and settlement engine.
 * Caller must enforce max_duration_seconds in Asterisk and invoke settle exactly once from CDR/ hangup.
 * The service intentionally fails closed on unknown extensions, destinations, rates or stale subscriptions.
 */
final class CallAuthorizationService
{
    public function __construct(private readonly PDO $pdo) {}

    public function saveRate(string $prefix, string $destinationClass, int $ratePencePerMinute, int $connectionFeePence, int $incrementSeconds, string $actor): void
    {
        if (!preg_match('/^[0-9+]{1,16}$/', $prefix) || !preg_match('/^[a-z0-9_]{2,40}$/', $destinationClass) || $ratePencePerMinute < 0 || $connectionFeePence < 0 || $incrementSeconds < 1 || $incrementSeconds > 3600 || trim($actor) === '') {
            throw new DomainException('Invalid destination rate configuration.');
        }
        $q = $this->pdo->prepare("INSERT INTO tomfmc_rates (prefix,destination_class,rate_pence_per_minute,connection_fee_pence,billing_increment_seconds,status,created_at,updated_at)
            VALUES (:prefix,:class,:rate,:fee,:increment,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE destination_class=VALUES(destination_class),rate_pence_per_minute=VALUES(rate_pence_per_minute),connection_fee_pence=VALUES(connection_fee_pence),billing_increment_seconds=VALUES(billing_increment_seconds),status='active',updated_at=UTC_TIMESTAMP()");
        $q->execute([':prefix'=>$prefix,':class'=>$destinationClass,':rate'=>$ratePencePerMinute,':fee'=>$connectionFeePence,':increment'=>$incrementSeconds]);
        $this->audit($actor,'rate_saved',$prefix,$destinationClass . '; ' . $ratePencePerMinute . ' pence/min');
    }

    public function authorize(string $extension, string $destination, string $uniqueId, int $maxDurationSeconds = 3600): array
    {
        if (!preg_match('/^[0-9A-Za-z*#._-]{1,40}$/', $extension) || !preg_match('/^[0-9+*#]{2,80}$/', $destination) || trim($uniqueId) === '' || strlen($uniqueId) > 150 || $maxDurationSeconds < 1 || $maxDurationSeconds > 7200) {
            throw new DomainException('Call request is invalid.');
        }
        $this->pdo->beginTransaction();
        try {
            $existing = $this->pdo->prepare('SELECT state,max_duration_seconds FROM tomfmc_call_reservations WHERE uniqueid=:uid FOR UPDATE');
            $existing->execute([':uid'=>$uniqueId]);
            if ($existing->fetch(PDO::FETCH_ASSOC)) throw new DomainException('Call identifier has already been used.');

            $extensionQuery = $this->pdo->prepare("SELECT a.id,a.account_type,a.balance_pence,a.status,e.extension
                FROM tomfmc_extensions e JOIN tomfmc_accounts a ON a.id=e.account_id
                WHERE e.extension=:extension FOR UPDATE");
            $extensionQuery->execute([':extension'=>$extension]);
            $account = $extensionQuery->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['status'] !== 'active') throw new DomainException('Extension is not assigned to an active billing account.');

            $rateQuery = $this->pdo->prepare("SELECT prefix,destination_class,rate_pence_per_minute,connection_fee_pence,billing_increment_seconds
                FROM tomfmc_rates WHERE status='active' AND :destination LIKE CONCAT(prefix,'%') ORDER BY CHAR_LENGTH(prefix) DESC LIMIT 1");
            $rateQuery->execute([':destination'=>$destination]);
            $rate = $rateQuery->fetch(PDO::FETCH_ASSOC);
            if (!$rate) throw new DomainException('No active rate exists for this destination.');

            $subscriptionId = null;
            $reservePence = 0;
            $reserveSeconds = 0;
            $maxCharge = 0;
            if ($account['account_type'] === 'payg') {
                $billable = (int)(ceil($maxDurationSeconds / (int)$rate['billing_increment_seconds']) * (int)$rate['billing_increment_seconds']);
                $maxCharge = (int)$rate['connection_fee_pence'] + (int)ceil($billable * (int)$rate['rate_pence_per_minute'] / 60);
                $reservePence = $maxCharge;
                if ((int)$account['balance_pence'] < $reservePence) throw new DomainException('Insufficient PAYG credit for the configured maximum call duration.');
                $newBalance = (int)$account['balance_pence'] - $reservePence;
                $update = $this->pdo->prepare('UPDATE tomfmc_accounts SET balance_pence=:balance,updated_at=UTC_TIMESTAMP() WHERE id=:id');
                $update->execute([':balance'=>$newBalance,':id'=>$account['id']]);
                $this->ledger((int)$account['id'],-$reservePence,$newBalance,'call_reserve',$uniqueId,'Reserved maximum call charge');
            } elseif ($account['account_type'] === 'contract') {
                $subQuery = $this->pdo->prepare("SELECT s.id,s.period_start,s.period_end,p.plan_type,p.included_minutes,p.included_destinations
                    FROM tomfmc_subscriptions s JOIN tomfmc_plans p ON p.id=s.plan_id
                    WHERE s.account_id=:account AND s.status='active' AND s.period_start<=CURDATE() AND s.period_end>=CURDATE()
                    ORDER BY s.id DESC LIMIT 1 FOR UPDATE");
                $subQuery->execute([':account'=>$account['id']]);
                $sub = $subQuery->fetch(PDO::FETCH_ASSOC);
                if (!$sub) throw new DomainException('No active paid contract subscription covers today.');
                $destinations = json_decode((string)$sub['included_destinations'],true) ?: [];
                if (!in_array($rate['destination_class'],$destinations,true)) throw new DomainException('Destination is not included in this contract package.');
                if ($sub['plan_type'] === 'minute_bundle') {
                    $usage = $this->pdo->prepare('SELECT id,used_seconds FROM tomfmc_allowance_usage WHERE subscription_id=:sub AND destination_class=:class AND period_start=:start AND period_end=:end FOR UPDATE');
                    $usage->execute([':sub'=>$sub['id'],':class'=>$rate['destination_class'],':start'=>$sub['period_start'],':end'=>$sub['period_end']]);
                    $used = $usage->fetch(PDO::FETCH_ASSOC);
                    $reserveSeconds = $maxDurationSeconds;
                    if ((int)($used['used_seconds'] ?? 0) + $reserveSeconds > ((int)$sub['included_minutes'] * 60)) throw new DomainException('Insufficient included minutes for the configured maximum call duration.');
                    if ($used) {
                        $uq = $this->pdo->prepare('UPDATE tomfmc_allowance_usage SET used_seconds=used_seconds+:seconds WHERE id=:id');
                        $uq->execute([':seconds'=>$reserveSeconds,':id'=>$used['id']]);
                    } else {
                        $uq = $this->pdo->prepare('INSERT INTO tomfmc_allowance_usage (subscription_id,destination_class,period_start,period_end,used_seconds) VALUES (:sub,:class,:start,:end,:seconds)');
                        $uq->execute([':sub'=>$sub['id'],':class'=>$rate['destination_class'],':start'=>$sub['period_start'],':end'=>$sub['period_end'],':seconds'=>$reserveSeconds]);
                    }
                } elseif ($sub['plan_type'] !== 'unlimited') {
                    throw new DomainException('Unsupported contract plan type.');
                }
                $subscriptionId = (int)$sub['id'];
            } else {
                throw new DomainException('Unsupported billing account type.');
            }

            $insert = $this->pdo->prepare("INSERT INTO tomfmc_call_reservations
                (uniqueid,account_id,subscription_id,source_extension,destination,destination_class,max_duration_seconds,reserved_seconds,reserved_pence,state,expires_at,created_at)
                VALUES (:uid,:account,:sub,:extension,:destination,:class,:max,:seconds,:pence,'authorised',DATE_ADD(UTC_TIMESTAMP(),INTERVAL :ttl SECOND),UTC_TIMESTAMP())");
            $ttl = $maxDurationSeconds + 600;
            $insert->bindValue(':uid',$uniqueId); $insert->bindValue(':account',(int)$account['id'],PDO::PARAM_INT);
            $insert->bindValue(':sub',$subscriptionId,PDO::PARAM_INT); $insert->bindValue(':extension',$extension);
            $insert->bindValue(':destination',$destination); $insert->bindValue(':class',$rate['destination_class']);
            $insert->bindValue(':max',$maxDurationSeconds,PDO::PARAM_INT); $insert->bindValue(':seconds',$reserveSeconds,PDO::PARAM_INT);
            $insert->bindValue(':pence',$reservePence,PDO::PARAM_INT); $insert->bindValue(':ttl',$ttl,PDO::PARAM_INT);
            $insert->execute();
            $this->pdo->commit();
            return ['authorised'=>true,'uniqueid'=>$uniqueId,'max_duration_seconds'=>$maxDurationSeconds,'billing_type'=>$account['account_type'],'reserved_pence'=>$reservePence,'destination_class'=>$rate['destination_class']];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function settle(string $uniqueId, int $answeredSeconds): int
    {
        if ($answeredSeconds < 0 || $answeredSeconds > 86400) throw new DomainException('Call duration is invalid.');
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare('SELECT * FROM tomfmc_call_reservations WHERE uniqueid=:uid FOR UPDATE');
            $q->execute([':uid'=>$uniqueId]);
            $reservation = $q->fetch(PDO::FETCH_ASSOC);
            if (!$reservation || $reservation['state'] !== 'authorised') throw new DomainException('Call has no unsettled authorisation.');
            $billSeconds = min($answeredSeconds,(int)$reservation['max_duration_seconds']);
            $rateQuery = $this->pdo->prepare('SELECT rate_pence_per_minute,connection_fee_pence,billing_increment_seconds FROM tomfmc_rates WHERE prefix=(SELECT MAX(prefix) FROM tomfmc_rates WHERE status=\'active\' AND :destination LIKE CONCAT(prefix,\'%\')) AND status=\'active\' LIMIT 1');
            $rateQuery->execute([':destination'=>$reservation['destination']]);
            $rate = $rateQuery->fetch(PDO::FETCH_ASSOC);
            if (!$rate) throw new DomainException('The call tariff disappeared before settlement.');
            $actual = 0;
            if ((int)$reservation['reserved_pence'] > 0) {
                if ($billSeconds > 0) {
                    $rounded = (int)(ceil($billSeconds / (int)$rate['billing_increment_seconds']) * (int)$rate['billing_increment_seconds']);
                    $actual = (int)$rate['connection_fee_pence'] + (int)ceil($rounded * (int)$rate['rate_pence_per_minute'] / 60);
                }
                $actual = min($actual,(int)$reservation['reserved_pence']);
                $refund = (int)$reservation['reserved_pence'] - $actual;
                $balanceQ = $this->pdo->prepare('SELECT balance_pence FROM tomfmc_accounts WHERE id=:id FOR UPDATE');
                $balanceQ->execute([':id'=>$reservation['account_id']]);
                $balance = (int)$balanceQ->fetchColumn() + $refund;
                $update = $this->pdo->prepare('UPDATE tomfmc_accounts SET balance_pence=:balance,updated_at=UTC_TIMESTAMP() WHERE id=:id');
                $update->execute([':balance'=>$balance,':id'=>$reservation['account_id']]);
                if ($refund > 0) $this->ledger((int)$reservation['account_id'],$refund,$balance,'call_refund',$uniqueId,'Unused call reservation refunded');
                $charge = $this->pdo->prepare('INSERT INTO tomfmc_ledger (account_id,entry_type,amount_pence,balance_after_pence,reference_type,reference_id,idempotency_key,description,created_at) VALUES (:account,\'call_charge\',:amount,:balance,\'call\',:ref,:key,\'Rated telephone call\',UTC_TIMESTAMP())');
                $charge->execute([':account'=>$reservation['account_id'],':amount'=>-$actual,':balance'=>$balance,' :ref'=>$uniqueId,':ref'=>$uniqueId,':key'=>'call-charge:'.$uniqueId]);
            } elseif ($reservation['subscription_id']) {
                $updateUsage = $this->pdo->prepare('UPDATE tomfmc_allowance_usage SET used_seconds=GREATEST(0,used_seconds-:reserved+:actual) WHERE subscription_id=:sub AND destination_class=:class');
                $updateUsage->execute([':reserved'=>(int)$reservation['reserved_seconds'],':actual'=>$billSeconds,':sub'=>$reservation['subscription_id'],':class'=>$reservation['destination_class']]);
            }
            $usage = $this->pdo->prepare("INSERT INTO tomfmc_call_usage (account_id,subscription_id,uniqueid,source_extension,destination,destination_class,answered_seconds,charge_pence,rating_status,started_at,rated_at)
                VALUES (:account,:sub,:uid,:extension,:destination,:class,:seconds,:charge,'rated',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
            $usage->execute([':account'=>$reservation['account_id'],':sub'=>$reservation['subscription_id'],':uid'=>$uniqueId,':extension'=>$reservation['source_extension'],':destination'=>$reservation['destination'],':class'=>$reservation['destination_class'],':seconds'=>$billSeconds,':charge'=>$actual]);
            $finish = $this->pdo->prepare("UPDATE tomfmc_call_reservations SET state='settled',settled_at=UTC_TIMESTAMP(),actual_seconds=:seconds,actual_pence=:pence WHERE id=:id AND state='authorised'");
            $finish->execute([':seconds'=>$billSeconds,':pence'=>$actual,':id'=>$reservation['id']]);
            if ($finish->rowCount() !== 1) throw new DomainException('Call settlement was already processed.');
            $this->pdo->commit();
            return $actual;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function ledger(int $accountId,int $amount,int $balance,string $type,string $uid,string $description): void
    {
        $q=$this->pdo->prepare('INSERT INTO tomfmc_ledger (account_id,entry_type,amount_pence,balance_after_pence,reference_type,reference_id,idempotency_key,description,created_at) VALUES (:account,:type,:amount,:balance,\'call\',:ref,:key,:description,UTC_TIMESTAMP())');
        $q->execute([':account'=>$accountId,':type'=>$type,':amount'=>$amount,':balance'=>$balance,':ref'=>$uid,':key'=>$type.':'.$uid,':description'=>$description]);
    }

    private function audit(string $actor,string $action,string $id,string $details): void
    {
        $q=$this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id,action,entity_type,entity_id,details,created_at) VALUES (:actor,:action,\'rate\',:id,:details,UTC_TIMESTAMP())');
        $q->execute([':actor'=>$actor,':action'=>$action,':id'=>$id,':details'=>$details]);
    }
}
