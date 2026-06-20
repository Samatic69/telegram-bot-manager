<?php
declare(strict_types=1);

require_once __DIR__ . '/../Queue/PendingQueue.php';

final class MtCoordinator
{
    private float $startedAt;
    private int $budgetSeconds;

    public function __construct(
        private PendingQueue $queue,
        private Logger       $logger,
        private TmpManager   $tmp,
        private \danog\MadelineProto\API $mp
    ) {}

    public function runStep(int $budgetSeconds = 6): void
    {
        $this->startedAt = microtime(true);
        $this->budgetSeconds = $budgetSeconds;

        $jobId = $this->queue->findFirstByStatus([
            'mt_forwarded',
            'mt_locating_media',
            'mt_downloading',
            'mt_relaying',
        ]);

        if (!$jobId) return;

        $job = $this->queue->get($jobId);
        if (!$job) return;

        try {
            switch ($job['status']) {

                case 'mt_forwarded':
                    $this->queue->update($jobId, ['status' => 'mt_locating_media']);
                    break;

                case 'mt_locating_media':
                    if ($this->locateMarkerAndMedia($jobId, $job)) {
                        $this->queue->update($jobId, ['status' => 'mt_downloading']);
                    }
                    break;

                case 'mt_downloading':
                    if ($this->downloadMedia($jobId, $job)) {
                        $this->queue->update($jobId, ['status' => 'mt_relaying']);
                    }
                    break;

                case 'mt_relaying':
                    // مرحله ۴
                    break;
            }
        } catch (\Throwable $e) {
            $this->logger->error('mtc_exception', [
                'job' => $jobId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /* ================= helpers ================= */

    private function timeExceeded(): bool
    {
        return (microtime(true) - $this->startedAt) >= $this->budgetSeconds;
    }

    /* ---------- مرحله ۲ ---------- */
    private function locateMarkerAndMedia(string $jobId, array $job): bool
    {
        if ($this->timeExceeded()) return false;

        $marker = 'JOB:' . $jobId;
        $peers  = [];

        if (!empty($job['mt_peer'])) {
            $peers[] = $job['mt_peer'];
        }

        try {
            $me = $this->mp->getSelf();
            if (!empty($me['username'])) $peers[] = '@' . $me['username'];
            if (!empty($me['id']))       $peers[] = (int)$me['id'];
        } catch (\Throwable) {}

        $peers = array_unique($peers);

        foreach ($peers as $peer) {
            if ($this->timeExceeded()) return false;

            try {
                $history = $this->mp->messages->getHistory([
                    'peer'  => $peer,
                    'limit' => 50,
                ]);
            } catch (\Throwable) {
                continue;
            }

            foreach ($history['messages'] ?? [] as $idx => $msg) {
                if (empty($msg['message'])) continue;
                if (strpos($msg['message'], $marker) === false) continue;

                $mediaMsg = $history['messages'][$idx - 1]
                         ?? $history['messages'][$idx + 1]
                         ?? null;

                if (!$mediaMsg || empty($mediaMsg['media'])) continue;

                $this->queue->update($jobId, [
                    'mt_marker_mid' => (int)$msg['id'],
                    'mt_media_mid'  => (int)$mediaMsg['id'],
                    'mt_peer'       => $peer,
                ]);

                $this->logger->info('mtc_media_located', [
                    'job' => $jobId,
                    'peer' => $peer,
                ]);

                return true;
            }
        }

        return false;
    }

    /* ---------- مرحله ۳ ---------- */
    private function downloadMedia(string $jobId, array $job): bool
    {
        if ($this->timeExceeded()) return false;

        if (empty($job['mt_peer']) || empty($job['mt_media_mid'])) {
            return false;
        }

        $finalPath = $this->tmp->path(
            'downloads',
            $jobId . '_' . ($job['name'] ?? 'file')
        );
        $partPath = $finalPath . '.part';

        try {
            $this->logger->info('mtc_download_start', [
                'job' => $jobId,
                'path' => $finalPath,
            ]);

            $this->mp->downloadToFile([
                'peer' => $job['mt_peer'],
                'id'   => $job['mt_media_mid'],
            ], $partPath);

            if (!file_exists($partPath) || filesize($partPath) <= 0) {
                return false;
            }

            rename($partPath, $finalPath);

            $this->queue->update($jobId, [
                'local_path' => $finalPath,
                'bytes'      => filesize($finalPath),
            ]);

            $this->logger->info('mtc_download_done', [
                'job' => $jobId,
                'bytes' => filesize($finalPath),
            ]);

            return true;

        } catch (\Throwable $e) {
            $this->logger->warning('mtc_download_failed', [
                'job' => $jobId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}