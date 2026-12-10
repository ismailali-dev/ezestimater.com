<?php

namespace App\Console\Commands;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Emails the new sign-ups of the previous Monday-Sunday (Pacific time), with the account
 * list attached as CSV. Scheduled every Monday in App\Console\Kernel.
 */
class SendWeeklySignupReport extends Command
{
    private const TIMEZONE = 'America/Los_Angeles';

    /** Test accounts left out of the report (SQL LIKE). Add the team's own emails or domains here. */
    private const TEST_EMAILS = [
        '%@email.tmp',
        '%@yopmail.%',
        '%@example.com',
        '%@example.org',
        '%@example.net',
    ];

    private const COLUMNS = [
        'first_name', 'last_name', 'email', 'phone', 'position', 'company_name', 'company_address',
        'account_role', 'sign_up_date', 'source', 'promo_code', 'platform', 'current_plan_or_trial_status',
    ];

    private const SOURCE_LABELS = [
        'website' => 'Website',
        'email' => 'EZEMAIL26 (email)',
        'expo' => 'LAEXPO26 (expo)',
        'cold_call' => 'EZCALL26 (cold call)',
        'survey' => 'EZSURVEY26 (survey)',
    ];

    protected $signature = 'reports:weekly-signups
        {--from= : First day, YYYY-MM-DD Pacific time (default: last Monday)}
        {--to= : Last day, YYYY-MM-DD, included (default: last Sunday)}
        {--email=ismail.ali@hiqain.com : Who receives it, comma separated}
        {--dry-run : Show the numbers without sending the email}';

    protected $description = 'Email the new sign-ups of last week (Monday-Sunday, Pacific time) as a CSV';

    public function handle()
    {
        try {
            [$from, $to] = $this->period();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $rows = $this->signups($from, $to);
        $summary = $this->summary($rows, $from, $to);
        $this->line($summary);

        if ($this->option('dry-run')) {
            $this->comment('Dry run: no email sent.');
            return 0;
        }

        $recipients = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('email')))));
        if (!$recipients) {
            $this->error('No recipient. Pass --email=someone@company.com');
            return 1;
        }

        $csv = $this->csv($rows);
        $fileName = "signups-{$from->toDateString()}-to-{$to->toDateString()}.csv";
        $subject = "EZ Estimater weekly sign-ups: {$from->toDateString()} to {$to->toDateString()}";

        Mail::raw($summary, function ($message) use ($recipients, $subject, $csv, $fileName) {
            $message->to($recipients)->subject($subject)->attachData($csv, $fileName, ['mime' => 'text/csv']);
        });

        $this->info('Sent to ' . implode(', ', $recipients));
        return 0;
    }

    /** [first day, last day] in Pacific time. Without --from/--to: the previous Monday to Sunday. */
    private function period(): array
    {
        $from = $this->option('from');
        $to = $this->option('to');

        if (!$from && !$to) {
            $monday = Carbon::now(self::TIMEZONE)->startOfWeek(Carbon::MONDAY)->subWeek();

            return [$monday, $monday->copy()->addDays(6)];
        }

        foreach ([$from, $to] as $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
                throw new \InvalidArgumentException('Pass both --from and --to as YYYY-MM-DD.');
            }
        }

        $start = Carbon::createFromFormat('!Y-m-d', $from, self::TIMEZONE);
        $end = Carbon::createFromFormat('!Y-m-d', $to, self::TIMEZONE);

        if ($end->lt($start)) {
            throw new \InvalidArgumentException('--to is before --from.');
        }

        return [$start, $end];
    }

    private function signups(Carbon $from, Carbon $to): array
    {
        // Timestamps are stored in UTC. The end is the start of the day after the last day.
        $bindings = [
            User::class,
            $from->copy()->startOfDay()->utc()->toDateTimeString(),
            $to->copy()->addDay()->startOfDay()->utc()->toDateTimeString(),
        ];

        $excludeTests = '';
        foreach (self::TEST_EMAILS as $pattern) {
            $excludeTests .= ' AND u.email NOT LIKE ? AND o.email NOT LIKE ?';
            array_push($bindings, $pattern, $pattern);
        }

        $rows = DB::select("
            SELECT
                u.first_name AS first_name,
                u.last_name AS last_name,
                u.email AS email,
                u.phone AS phone,
                u.position AS position,
                c.name AS company_name,
                c.address AS company_address,
                IF(u.is_admin = 1, 'owner', 'sub-user') AS account_role,
                COALESCE(u.trial_started_at, u.created_at) AS sign_up_date,
                COALESCE(NULLIF(o.source, ''), 'website') AS source,
                pc.code AS promo_code,
                COALESCE((
                    SELECT CASE d.device_type WHEN 'ios' THEN 'iPhone' WHEN 'android' THEN 'Android' END
                    FROM devices d
                    WHERE d.deviceable_id = u.id
                      AND d.deviceable_type = ?
                      AND d.deleted_at IS NULL
                      AND d.device_type IN ('ios', 'android')
                    ORDER BY d.updated_at DESC, d.id DESC
                    LIMIT 1
                ), 'Unknown') AS platform,
                CASE
                    WHEN p.user_id IS NOT NULL
                        THEN CONCAT('Paid: ', p.modules, ' (renews/ends ', p.next_renewal, ')')
                    WHEN o.trial_ends_at IS NOT NULL AND o.trial_ends_at >= NOW()
                        THEN CONCAT('Trial active (started ', DATE(o.trial_started_at), ', ends ', DATE(o.trial_ends_at), ')')
                    ELSE 'Free'
                END AS current_plan_or_trial_status
            FROM users u
            LEFT JOIN users o ON o.id = IF(u.is_admin = 1, u.id, u.parent_id)
            LEFT JOIN companies c ON c.id = COALESCE(u.company_id, o.company_id)
            LEFT JOIN promo_codes pc ON pc.id = o.signup_promo_code_id
            LEFT JOIN (
                SELECT
                    user_id,
                    GROUP_CONCAT(DISTINCT title ORDER BY title SEPARATOR '; ') AS modules,
                    DATE(MAX(COALESCE(ends_at, renewable_date))) AS next_renewal
                FROM subscriptions
                WHERE amount > 0
                  AND is_active = 1
                  AND status <> 'expired'
                  AND (ends_at >= NOW() OR (ends_at IS NULL AND is_cancelled = 0))
                GROUP BY user_id
            ) p ON p.user_id = o.id
            WHERE (u.role_id IS NULL OR u.role_id <> 1)
              AND u.status = 1
              AND u.deleted_at IS NULL
              AND (u.is_admin = 1 OR o.deleted_at IS NULL)
              AND COALESCE(u.trial_started_at, u.created_at) >= ?
              AND COALESCE(u.trial_started_at, u.created_at) < ?
              $excludeTests
            ORDER BY COALESCE(o.created_at, u.created_at), u.is_admin DESC, u.created_at
        ", $bindings);

        return array_map(function ($row) {
            $row = (array) $row;
            // Converted here, not in SQL, so daylight saving time is always right.
            $row['sign_up_date'] = Carbon::parse($row['sign_up_date'], 'UTC')->setTimezone(self::TIMEZONE)->toDateString();

            return $row;
        }, $rows);
    }

    /** Email body. Only owner accounts count as sign-ups; sub-users are added by existing customers. */
    private function summary(array $rows, Carbon $from, Carbon $to): string
    {
        $owners = array_filter($rows, function ($row) {
            return $row['account_role'] === 'owner';
        });

        $bySource = array_fill_keys(array_keys(self::SOURCE_LABELS), 0);
        foreach (array_count_values(array_column($owners, 'source')) as $source => $count) {
            $bySource[$source] = $count;
        }
        $byPhone = array_merge(['iPhone' => 0, 'Android' => 0, 'Unknown' => 0], array_count_values(array_column($owners, 'platform')));

        $lines = [
            'EZ Estimater weekly report',
            "{$from->toDateString()} to {$to->toDateString()} (Pacific time, test accounts excluded)",
            '',
            'New sign-ups: ' . count($owners),
            '',
            'By source',
        ];
        foreach ($bySource as $source => $count) {
            $lines[] = '  ' . (self::SOURCE_LABELS[$source] ?? ucfirst($source)) . ": $count";
        }

        $lines[] = '';
        $lines[] = 'By phone';
        foreach ($byPhone as $phone => $count) {
            $lines[] = "  $phone: $count";
        }

        $lines[] = '';
        $lines[] = 'Phone is the device the account signed up on. It is not the App Store / Google Play download count.';
        $lines[] = 'The attached CSV lists the accounts. Sub-users listed there and not counted above: ' . (count($rows) - count($owners));

        return implode("\n", $lines);
    }

    private function csv(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // lets Excel read accented names correctly
        fputcsv($out, self::COLUMNS);

        foreach ($rows as $row) {
            fputcsv($out, array_map(function ($column) use ($row) {
                $value = (string) ($row[$column] ?? '');
                // Users type these values: stop Excel running one as a formula (phone numbers stay as they are).
                $formula = preg_match('/^[=+\-@]/', $value) && !preg_match('/^[+\-]?[\d\s().\-]+$/', $value);

                return $formula ? "'" . $value : $value;
            }, self::COLUMNS));
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
