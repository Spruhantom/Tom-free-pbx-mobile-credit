<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use DomainException;
use PDO;
use Throwable;

/**
 * Transactional pre-call authorisation and post-call settlement.
 * This is a service layer only: never enable it until the documented Asterisk
 * dialplan hook, absolute call timeout and hangup settlement are tested together.
 */
final class CallAuthorizationService
{
    public function __construct(private readonly PDO $pdo) {}

    public static function validateEffectiveDates(string $effectiveFrom, ?string $effectiveUntil): void
    {
        $valid = static function (string $value): bool {
            $date = \\DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            return $date !== false && $date->format('Y-m-d') === $value;
        };
        if (!$valid($effectiveFrom) || ($effectiveUntil !== null && ($effectiveUntil === '' || !$valid($effectiveUntil) || $effectiveUntil < $effectiveFrom))) {
            throw new DomainException('Tariff dates must be valid YYYY-MM-DD dates, and the end date cannot be before the start date.');
        }
    }

    public function saveRate(string $prefix,string $destinationClass,int $ratePencePerMinute,int $connectionFeePence,int $incrementSeconds,string $effectiveFrom,?string $effectiveUntil,string $actor): void
    {
        self::validateEffectiveDates($effectiveFrom, $effectiveUntil);
        if (!preg_match('/^[0-9+]{1,16}$/',$prefix) || !preg_match('/^[a-z0-9_]{2,40}$/',$destinationClass)
            || $ratePencePerMinute<0 || $connectionFeePence<0 || $incrementSeconds<1 || $incrementSeconds>3600 || trim($actor)==='') {
            throw new DomainException('Invalid destination rate configuration.');
        }
        $this->pdo->beginTransaction();
        try {
            $history=$this->pdo->prepare("SELECT id,effective_from,effective_until FROM tomfmc_rates WHERE prefix=:prefix ORDER BY effective_from DESC FOR UPDATE");
            $history->execute([':prefix'=>$prefix]);
            $versions=$history->fetchAll(PDO::FETCH_ASSOC);
            if ($versions) {
                $latest=$versions[0];
                if ($effectiveFrom <= (string)$latest['effective_from']) throw new DomainException('A tariff version must start after the latest version for this prefix.');
                if ($latest['effective_until'] !== null && $effectiveFrom <= (string)$latest['effective_until']) throw new DomainException('The new tariff overlaps the previous effective period.');
                if ($latest['effective_until'] === null) {
                    $previousEnd=(new \\DateTimeImmutable($effectiveFrom))->modify('-1 day')->format('Y-m-d');
                    $close=$this->pdo->prepare("UPDATE tomfmc_rates SET effective_until=:end,updated_at=UTC_TIMESTAMP() WHERE id=:id AND effective_until IS NULL");
                    $close->execute([':end'=>$previousEnd,':id'=>$latest['id']]);
                    if ($close->rowCount() !== 1) throw new DomainException('The previous tariff could not be closed safely.');
                }
            }
            $q=$this->pdo->prepare("INSERT INTO tomfmc_rates
                (prefix,destination_class,rate_pence_per_minute,connection_fee_pence,billing_increment_seconds,effective_from,effective_until,status,created_at,updated_at)
                VALUES (:prefix,:class,:rate,:fee,:increment,:from_date,:until_date,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
            $q->execute([':prefix'=>$prefix,':class'=>$destinationClass,':rate'=>$ratePencePerMinute,':fee'=>$connectionFeePence,
                ':increment'=>$incrementSeconds,':from_date'=>$effectiveFrom,':until_date'=>$effectiveUntil]);
            $this->audit($actor,'rate_version_created',$prefix,$destinationClass.'; '.$ratePencePerMinute.' pence/min; '.$effectiveFrom.' to '.($effectiveUntil ?? 'open'));
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }


    public function setOverageLimit(int $accountId,int $limitPence,string $actor): void
    {
        if ($accountId<1 || $limitPence<0 || $limitPence>500000 || trim($actor)==='') {
            throw new DomainException('Overage limit must be between £0.00 and £5,000.00.');
        }
        $q=$this->pdo->prepare("UPDATE tomfmc_accounts SET overage_limit_pence=:limit,updated_at=UTC_TIMESTAMP()
            WHERE id=:id AND account_type='contract'");
        $q->execute([':limit'=>$limitPence,':id'=>$accountId]);
        if ($q->rowCount()!==1) {
            $check=$this->pdo->prepare("SELECT id FROM tomfmc_accounts WHERE id=:id AND account_type='contract'");
            $check->execute([':id'=>$accountId]);
            if (!$check->fetchColumn()) throw new DomainException('Contract account was not found.');
        }
        $this->audit($actor,'overage_limit_saved',(string)$accountId,'Monthly overage limit: '.$limitPence.' pence');
    }

    public function authorize(string $extension,string $destination,string $uniqueId,int $maxDurationSeconds=3600): array
    {
        if (!preg_match('/^[0-9A-Za-z*#._-]{1,40}$/',$extension) || !preg_match('/^[0-9+*#]{2,80}$/',$destination)
            || trim($uniqueId)==='' || strlen($uniqueId)>150 || $maxDurationSeconds<1 || $maxDurationSeconds>7200) {
            throw new DomainException('Call request is invalid.');
        }
        $this->pdo->beginTransaction();
        try {
            $duplicate=$this->pdo->prepare('SELECT id FROM tomfmc_call_reservations WHERE uniqueid=:uid FOR UPDATE');
            $duplicate->execute([':uid'=>$uniqueId]);
            if ($duplicate->fetchColumn()) throw new DomainException('Call identifier has already been used.');

            $aq=$this->pdo->prepare("SELECT a.id,a.account_type,a.balance_pence,a.status,a.overage_limit_pence
                FROM tomfmc_extensions e JOIN tomfmc_accounts a ON a.id=e.account_id
                WHERE e.extension=:extension FOR UPDATE");
            $aq->execute([':extension'=>$extension]);
            $account=$aq->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['status']!=='active') throw new DomainException('Extension is not assigned to an active billing account.');

            $rq=$this->pdo->prepare("SELECT id,prefix,destination_class,rate_pence_per_minute,connection_fee_pence,billing_increment_seconds
                FROM tomfmc_rates WHERE status='active' AND effective_from<=CURDATE()
                  AND (effective_until IS NULL OR effective_until>=CURDATE())
                  AND :destination LIKE CONCAT(prefix,'%')
                ORDER BY CHAR_LENGTH(prefix) DESC LIMIT 1");
            $rq->execute([':destination'=>$destination]);
            $rate=$rq->fetch(PDO::FETCH_ASSOC);
            if (!$rate) throw new DomainException('No active tariff exists for this destination.');

            $subscriptionId=null; $reservedPence=0; $reservedSeconds=0; $overageReservedPence=0; $billingType=(string)$account['account_type']; $periodStart=null; $periodEnd=null;
            if ($account['account_type']==='payg') {
                $reservedPence=CallRating::chargePence($maxDurationSeconds,(int)$rate['rate_pence_per_minute'],
                    (int)$rate['connection_fee_pence'],(int)$rate['billing_increment_seconds']);
                if ((int)$account['balance_pence']<$reservedPence) throw new DomainException('Insufficient PAYG credit for the configured maximum call duration.');
                $balance=(int)$account['balance_pence']-$reservedPence;
                $u=$this->pdo->prepare('UPDATE tomfmc_accounts SET balance_pence=:balance,updated_at=UTC_TIMESTAMP() WHERE id=:id');
                $u->execute([':balance'=>$balance,':id'=>$account['id']]);
                $this->ledger((int)$account['id'],-$reservedPence,$balance,'call_reserve',$uniqueId,'Reserved maximum call charge');
            } elseif ($account['account_type']==='contract') {
                $sq=$this->pdo->prepare("SELECT s.id,s.period_start,s.period_end,p.plan_type,p.included_minutes,p.included_destinations, p.overage_rate_pence_per_minute,p.billing_increment_seconds,p.connection_fee_pence
                    FROM tomfmc_subscriptions s JOIN tomfmc_plans p ON p.id=s.plan_id
                    WHERE s.account_id=:account AND s.status='active' AND s.period_start<=CURDATE() AND s.period_end>=CURDATE()
                    ORDER BY s.id DESC LIMIT 1 FOR UPDATE");
                $sq->execute([':account'=>$account['id']]);
                $sub=$sq->fetch(PDO::FETCH_ASSOC);
                if (!$sub) throw new DomainException('No paid active contract covers today.');
                $destinations=json_decode((string)$sub['included_destinations'],true) ?: [];
                if (!in_array($rate['destination_class'],$destinations,true)) throw new DomainException('Destination is not included in this contract package.');
                $subscriptionId=(int)$sub['id']; $periodStart=$sub['period_start']; $periodEnd=$sub['period_end'];
                if ($sub['plan_type']==='minute_bundle') {
                    $reservedSeconds=$maxDurationSeconds;
                    $uq=$this->pdo->prepare("SELECT id,used_seconds FROM tomfmc_allowance_usage
                        WHERE subscription_id=:sub AND destination_class='all_included' AND period_start=:start AND period_end=:end FOR UPDATE");
                    $uq->execute([':sub'=>$subscriptionId,':start'=>$periodStart,':end'=>$periodEnd]);
                    $usage=$uq->fetch(PDO::FETCH_ASSOC);
                    $used=(int)($usage['used_seconds'] ?? 0);
                    $remaining=max(0,(int)$sub['included_minutes']*60-$used);
                    $reservedSeconds=min($maxDurationSeconds,$remaining);
                    if ($usage && $reservedSeconds>0) {
                        $up=$this->pdo->prepare('UPDATE tomfmc_allowance_usage SET used_seconds=used_seconds+:seconds WHERE id=:id');
                        $up->execute([':seconds'=>$reservedSeconds,':id'=>$usage['id']]);
                    } elseif ($reservedSeconds>0) {
                        $up=$this->pdo->prepare("INSERT INTO tomfmc_allowance_usage (subscription_id,destination_class,period_start,period_end,used_seconds)
                            VALUES (:sub,'all_included',:start,:end,:seconds)");
                        $up->execute([':sub'=>$subscriptionId,':start'=>$periodStart,':end'=>$periodEnd,':seconds'=>$reservedSeconds]);
                    }
                    $overageSeconds=$maxDurationSeconds-$reservedSeconds;
                    if ($overageSeconds>0) {
                        $overageRate=(int)($sub['overage_rate_pence_per_minute'] ?? 0);
                        $overageLimit=(int)$account['overage_limit_pence'];
                        if ($overageRate<1 || $overageLimit<1) throw new DomainException('Included minutes are insufficient and contract overage is not enabled for this account.');
                        $rate['rate_pence_per_minute']=$overageRate;
                        $rate['connection_fee_pence']=(int)$sub['connection_fee_pence'];
                        $rate['billing_increment_seconds']=(int)$sub['billing_increment_seconds'];
                        $overageReservedPence=CallRating::chargePence($overageSeconds,$overageRate,(int)$sub['connection_fee_pence'],(int)$sub['billing_increment_seconds']);
                        $oq=$this->pdo->prepare("INSERT INTO tomfmc_overage_usage (subscription_id,period_start,period_end,reserved_pence,charged_pence) VALUES (:sub,:start,:end,0,0) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
                        $oq->execute([':sub'=>$subscriptionId,':start'=>$periodStart,':end'=>$periodEnd]);
                        $lock=$this->pdo->prepare("SELECT reserved_pence,charged_pence FROM tomfmc_overage_usage WHERE subscription_id=:sub AND period_start=:start AND period_end=:end FOR UPDATE");
                        $lock->execute([':sub'=>$subscriptionId,':start'=>$periodStart,':end'=>$periodEnd]);
                        $overage=$lock->fetch(PDO::FETCH_ASSOC);
                        if ((int)$overage['reserved_pence']+(int)$overage['charged_pence']+$overageReservedPence>$overageLimit) throw new DomainException('Contract overage spending limit would be exceeded.');
                        $reserve=$this->pdo->prepare("UPDATE tomfmc_overage_usage SET reserved_pence=reserved_pence+:amount WHERE subscription_id=:sub AND period_start=:start AND period_end=:end");
                        $reserve->execute([':amount'=>$overageReservedPence,':sub'=>$subscriptionId,':start'=>$periodStart,':end'=>$periodEnd]);
                        $reservedPence=$overageReservedPence;
                        $billingType='contract_overage';
                    }
                } elseif ($sub['plan_type']!=='unlimited') {
                    throw new DomainException('Unsupported contract package type.');
                }
            } else {
                throw new DomainException('Unsupported billing account type.');
            }

            $insert=$this->pdo->prepare("INSERT INTO tomfmc_call_reservations
                (uniqueid,account_id,subscription_id,billing_type,source_extension,destination,destination_class,
                 max_duration_seconds,reserved_seconds,reserved_pence,overage_reserved_pence,rate_pence_per_minute,connection_fee_pence,
                 billing_increment_seconds,allowance_period_start,allowance_period_end,state,expires_at,created_at)
                VALUES (:uid,:account,:sub,:billing,:extension,:destination,:class,:max,:seconds,:pence,:overage_pence,:rate,:fee,:increment,:period_start,:period_end,
                'authorised',DATE_ADD(UTC_TIMESTAMP(),INTERVAL :ttl SECOND),UTC_TIMESTAMP())");
            $insert->execute([
                ':uid'=>$uniqueId,':account'=>(int)$account['id'],':sub'=>$subscriptionId,':billing'=>$billingType,
                ':extension'=>$extension,':destination'=>$destination,':class'=>$rate['destination_class'],
                ':max'=>$maxDurationSeconds,':seconds'=>$reservedSeconds,':pence'=>$reservedPence,':overage_pence'=>$overageReservedPence,
                ':rate'=>(int)$rate['rate_pence_per_minute'],':fee'=>(int)$rate['connection_fee_pence'],
                ':increment'=>(int)$rate['billing_increment_seconds'],':period_start'=>$periodStart,':period_end'=>$periodEnd,
                ':ttl'=>$maxDurationSeconds+600
            ]);
            $this->pdo->commit();
            return ['authorised'=>true,'uniqueid'=>$uniqueId,'max_duration_seconds'=>$maxDurationSeconds,
                'billing_type'=>$billingType,'reserved_pence'=>$reservedPence,'overage_reserved_pence'=>$overageReservedPence,'destination_class'=>$rate['destination_class']];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function settle(string $uniqueId,int $answeredSeconds): int
    {
        if ($answeredSeconds<0 || $answeredSeconds>86400) throw new DomainException('Call duration is invalid.');
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT * FROM tomfmc_call_reservations WHERE uniqueid=:uid FOR UPDATE');
            $q->execute([':uid'=>$uniqueId]);
            $r=$q->fetch(PDO::FETCH_ASSOC);
            if (!$r || $r['state']!=='authorised') throw new DomainException('Call has no unsettled authorisation.');
            $seconds=min($answeredSeconds,(int)$r['max_duration_seconds']);
            $actual=0;
            if ($r['billing_type']==='payg') {
                if ($seconds>0) {
                    $actual=CallRating::chargePence($seconds,(int)$r['rate_pence_per_minute'],
                        (int)$r['connection_fee_pence'],(int)$r['billing_increment_seconds']);
                }
                $actual=min($actual,(int)$r['reserved_pence']);
                $refund=(int)$r['reserved_pence']-$actual;
                $bq=$this->pdo->prepare('SELECT balance_pence FROM tomfmc_accounts WHERE id=:id FOR UPDATE');
                $bq->execute([':id'=>$r['account_id']]);
                $balance=(int)$bq->fetchColumn()+$refund;
                $up=$this->pdo->prepare('UPDATE tomfmc_accounts SET balance_pence=:balance,updated_at=UTC_TIMESTAMP() WHERE id=:id');
                $up->execute([':balance'=>$balance,':id'=>$r['account_id']]);
                $ledgerUpdate=$this->pdo->prepare("UPDATE tomfmc_ledger SET entry_type='call_charge',amount_pence=:amount,
                    balance_after_pence=:balance,description='Rated telephone call' WHERE idempotency_key=:key");
                $ledgerUpdate->execute([':amount'=>-$actual,':balance'=>$balance,':key'=>'call_reserve:'.$uniqueId]);
                if ($ledgerUpdate->rowCount()!==1) throw new DomainException('Call reservation ledger entry could not be finalised.');
            } elseif (in_array($r['billing_type'],['contract','contract_overage'],true) && $r['reserved_seconds']>0) {
                $usageLock=$this->pdo->prepare("SELECT id FROM tomfmc_allowance_usage
                    WHERE subscription_id=:sub AND destination_class='all_included' AND period_start=:start AND period_end=:end FOR UPDATE");
                $usageLock->execute([':sub'=>$r['subscription_id'],':start'=>$r['allowance_period_start'],':end'=>$r['allowance_period_end']]);
                if (!$usageLock->fetchColumn()) throw new DomainException('Reserved contract allowance could not be reconciled.');
                $up=$this->pdo->prepare("UPDATE tomfmc_allowance_usage SET used_seconds=GREATEST(0,used_seconds-:reserved+:actual)
                    WHERE subscription_id=:sub AND destination_class='all_included' AND period_start=:start AND period_end=:end");
                $includedActual=min($seconds,(int)$r['reserved_seconds']);
                $up->execute([':reserved'=>(int)$r['reserved_seconds'],':actual'=>$includedActual,':sub'=>$r['subscription_id'],
                    ':start'=>$r['allowance_period_start'],':end'=>$r['allowance_period_end']]);
            }
            if ($r['billing_type']==='contract_overage') {
                $overageSeconds=max(0,$seconds-(int)$r['reserved_seconds']);
                $actual=$overageSeconds>0 ? CallRating::chargePence(
                    $overageSeconds,(int)$r['rate_pence_per_minute'],(int)$r['connection_fee_pence'],(int)$r['billing_increment_seconds']
                ) : 0;
                $actual=min($actual,(int)$r['overage_reserved_pence']);
                $overageUpdate=$this->pdo->prepare("UPDATE tomfmc_overage_usage
                    SET reserved_pence=GREATEST(0,reserved_pence-:reserved),charged_pence=charged_pence+:actual
                    WHERE subscription_id=:sub AND period_start=:start AND period_end=:end");
                $overageUpdate->execute([':reserved'=>(int)$r['overage_reserved_pence'],':actual'=>$actual,
                    ':sub'=>$r['subscription_id'],':start'=>$r['allowance_period_start'],':end'=>$r['allowance_period_end']]);
                if ($overageUpdate->rowCount()!==1) throw new DomainException('Contract overage reservation could not be settled.');
            }

            $usage=$this->pdo->prepare("INSERT INTO tomfmc_call_usage
                (account_id,subscription_id,uniqueid,source_extension,destination,destination_class,answered_seconds,charge_pence,rating_status,started_at,rated_at)
                VALUES (:account,:sub,:uid,:extension,:destination,:class,:seconds,:charge,'rated',:started,UTC_TIMESTAMP())");
            $usage->execute([':account'=>$r['account_id'],':sub'=>$r['subscription_id'],':uid'=>$uniqueId,
                ':extension'=>$r['source_extension'],':destination'=>$r['destination'],':class'=>$r['destination_class'],
                ':seconds'=>$seconds,':charge'=>$actual,':started'=>$r['created_at']]);
            $finish=$this->pdo->prepare("UPDATE tomfmc_call_reservations SET state='settled',settled_at=UTC_TIMESTAMP(),actual_seconds=:seconds,actual_pence=:pence
                WHERE id=:id AND state='authorised'");
            $finish->execute([':seconds'=>$seconds,':pence'=>$actual,':id'=>$r['id']]);
            if ($finish->rowCount()!==1) throw new DomainException('Call settlement was already processed.');
            $this->pdo->commit();
            return $actual;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function ledger(int $accountId,int $amount,int $balance,string $type,string $uid,string $description): void
    {
        $q=$this->pdo->prepare('INSERT INTO tomfmc_ledger (account_id,entry_type,amount_pence,balance_after_pence,reference_type,reference_id,idempotency_key,description,created_at)
            VALUES (:account,:type,:amount,:balance,\'call\',:ref,:key,:description,UTC_TIMESTAMP())');
        $q->execute([':account'=>$accountId,':type'=>$type,':amount'=>$amount,':balance'=>$balance,
            ':ref'=>$uid,':key'=>$type.':'.$uid,':description'=>$description]);
    }

    private function audit(string $actor,string $action,string $id,string $details): void
    {
        $q=$this->pdo->prepare('INSERT INTO tomfmc_audit (administrator_id,action,entity_type,entity_id,details,created_at)
            VALUES (:actor,:action,\'rate\',:id,:details,UTC_TIMESTAMP())');
        $q->execute([':actor'=>$actor,':action'=>$action,':id'=>$id,':details'=>$details]);
    }
}
