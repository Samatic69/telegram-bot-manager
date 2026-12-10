<?php
declare(strict_types=1);

require_once __DIR__ . '/PendingQueue.php';
require_once __DIR__ . '/../MTProto/MtWorkerClient.php';

/**
 * InternalJobRunner (Stage 2 - single webhook progression)
 *
 * روی هاست اشتراکی و بدون cron:
 * - هر وبهوک، حداکثر یک Job را یک/چند قدم کوتاه جلو می‌برد (با بودجه زمانی محدود)
 * - در مرحله trigger mtworker، درخواست را fire-and-forget می‌فرستیم تا وبهوک تایم‌اوت نشود
 */
final class InternalJobRunner
{
    public function __construct(
        private SettingsManager $settings,
        private Logger $logger,
        private TmpManager $tmp,
        private PendingQueue $queue,
        private SafeMessenger $messenger
    ) {}

    public function tick(int $budgetMs = 1200): void
    {
        $started = microtime(true);
        $jobs = $this->queue->all();
        $this->logger->debug('runner_tick_enter', ['jobs_count' => is_array($jobs) ? count($jobs) : 0]);

        if (!is_array($jobs) || !$jobs) {
            return;
        }

        foreach ($jobs as $jobId => $job) {
            if (!is_string($jobId) || !is_array($job)) {
                continue;
            }

            // بودجه زمانی
            $elapsedMs = (int)round((microtime(true) - $started) * 1000);
            if ($elapsedMs > $budgetMs) {
                $this->logger->debug('runner_budget_exit', ['job_id' => $jobId]);
                return;
            }

            $status = (string)($job['status'] ?? '');

            // فقط jobهای مربوط به MTProto را جلو ببریم
            if ($status === 'forwarded_to_mtproto' || $status === 'mt_forwarded') {
                $job = array_merge($job, ['status' => 'mt_locating_media']);
                $this->queue->put($jobId, $job);
                $this->logger->debug('runner_tick', ['job_id' => $jobId, 'from' => $status, 'to' => 'mt_locating_media']);
                // در همین tick یک قدم دیگر هم می‌توانیم برویم
                $job = $this->queue->get($jobId) ?: ($job + ['status' => 'mt_locating_media']);
                $status = 'mt_locating_media';
            }

            if ($status === 'mt_locating_media') {
                // cooldown ساده تا spam نشود
                $now = time();
                $lastTry = (int)($job['mtworker_last_try'] ?? 0);
                $tries = (int)($job['mtworker_tries'] ?? 0);

                $cooldown = 6; // ثانیه
                if ($lastTry > 0 && ($now - $lastTry) < $cooldown) {
                    $this->logger->debug('runner_mtworker_cooldown', [
                        'job_id' => $jobId,
                        'wait_s' => $cooldown - ($now - $lastTry),
                    ]);
                    return;
                }

                // ✅ ترتیب پارامترها درست شد: (SettingsManager, Logger)
                $client = new MtWorkerClient($this->settings, $this->logger);

                try {
                    $tries++;
                    $job = array_merge($job, [
                        'status' => 'mtworker_triggered',
                        'mtworker_last_try' => $now,
                        'mtworker_tries' => $tries,
                    ]);
                    // Persist before dispatch to avoid racing the worker's completion callback.
                    $this->queue->put($jobId, $job);
                    if (!$client->trigger($jobId)) {
                        throw new RuntimeException('MTProto worker trigger failed');
                    }

                    $this->logger->info('runner_mtworker_triggered', [
                        'job_id' => $jobId,
                        'tries'  => $tries,
                    ]);
                } catch (Throwable $e) {
                    $this->queue->put($jobId, array_merge($job, [
                        'status' => 'mt_locating_media',
                        'mtworker_last_try' => $now,
                        'mtworker_tries' => $tries,
                    ]));
                    $this->logger->warning('runner_mtworker_trigger_failed', [
                        'job_id' => $jobId,
                        'error'  => $e->getMessage(),
                    ]);
                }

                return;
            }

            // سایر وضعیت‌ها را این Runner فعلاً دست نمی‌زند
        }
    }
}
