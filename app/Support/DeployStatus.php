<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Which version is live and how the last deploy went, for the admin dashboard's System status
 * ("Version", ReadyChecks). Reads the two files the deploy scripts write on the server:
 * storage/app/deploy-stamp.json (scripts/write-deploy-stamp.sh) and the last finished "deploy" line
 * of storage/app/deploys.log (scripts/deploy-lib.sh deploy_log). Either may be missing on a fresh
 * install: that is "not recorded", not an error. Nothing here goes into the public /api/health.
 */
class DeployStatus
{
    /** How much of the end of the log is read: the last deploy is always near the end. */
    private const TAIL_BYTES = 65536;

    public function __construct(
        private readonly ?string $stampPath = null,
        private readonly ?string $logPath = null,
    ) {}

    /** @return array{commit: string, deployed_at: ?Carbon}|null */
    public function stamp(): ?array
    {
        $path = $this->stampPath ?? storage_path('app/deploy-stamp.json');
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data) || ! is_string($data['commit_short'] ?? null) || $data['commit_short'] === '') {
            return null;
        }

        return ['commit' => $data['commit_short'], 'deployed_at' => $this->time($data['deployed_at'] ?? null)];
    }

    /**
     * The last deploy that finished (a "started" line is half of one), as written by deploy_log.
     *
     * @return array{at: ?Carbon, status: string, commit: string, previous: string, reason: string}|null
     */
    public function lastDeploy(): ?array
    {
        $path = $this->logPath ?? storage_path('app/deploys.log');
        if (! is_file($path)) {
            return null;
        }
        $size = (int) @filesize($path);
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        fseek($handle, max(0, $size - self::TAIL_BYTES));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        foreach (array_reverse(preg_split('/\R/', trim($tail)) ?: []) as $line) {
            if (! preg_match('/^(\S+) deploy (.*)$/', $line, $m)) {
                continue;
            }
            preg_match_all('/(\w+)=(?:"([^"]*)"|(\S+))/', $m[2], $pairs, PREG_SET_ORDER);
            $fields = [];
            foreach ($pairs as $pair) {
                $fields[$pair[1]] = ($pair[2] ?? '') !== '' ? $pair[2] : ($pair[3] ?? '');
            }
            $status = $fields['status'] ?? '';
            if ($status === '' || $status === 'started') {
                continue;
            }

            return [
                'at' => $this->time($m[1]),
                'status' => $status,
                'commit' => $fields['commit'] ?? '',
                'previous' => $fields['previous'] ?? '',
                'reason' => $fields['reason'] ?? '',
            ];
        }

        return null;
    }

    /**
     * The "Version" row: pass when the last deploy went through (or nothing is recorded yet: skip), fail
     * when it was rolled back or failed, since the site is then still on the older version.
     *
     * @return array{status: 'pass'|'warn'|'fail'|'skip', detail: string, fix: string}
     */
    public function check(): array
    {
        $stamp = $this->stamp();
        $deploy = $this->lastDeploy();
        $running = $stamp
            ? 'Running '.$stamp['commit'].($stamp['deployed_at'] ? ', deployed '.$this->show($stamp['deployed_at']) : '')
            : 'Version not recorded';

        if (! $deploy) {
            return [
                'status' => $stamp ? 'pass' : 'skip',
                'detail' => $running.'. No deploy recorded yet.',
                'fix' => '',
            ];
        }

        $when = $deploy['at'] ? ' ('.$this->show($deploy['at']).')' : '';
        $reason = $deploy['reason'] !== '' ? ': '.$deploy['reason'] : '';

        return match ($deploy['status']) {
            'ok' => ['status' => 'pass', 'detail' => $running.'. Last deploy went through'.$when.'.', 'fix' => ''],
            'rolled-back' => [
                'status' => 'fail',
                'detail' => 'The last deploy was rolled back'.$when.$reason.'.'.($stamp ? ' Still r'.substr($running, 1).'.' : ''),
                'fix' => 'The last deploy was rolled back: the site is still on the older version. Send the deploy\'s last lines to whoever looks after the site.',
            ],
            default => [
                'status' => 'fail',
                'detail' => 'The last deploy did not finish ('.$deploy['status'].$reason.')'.$when.'. '.$running.'.',
                'fix' => 'Send the deploy\'s last lines to whoever looks after the site.',
            ],
        };
    }

    private function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private function show(Carbon $time): string
    {
        return $time->format('j M Y H:i');
    }
}
