<?php
// modules/MtProto/MtWorkerRunner.php

declare(strict_types=1);

final class MtWorkerRunner
{
    public static function tick(string $jobId): void
    {
        $queue = new PendingQueue();
        $job   = $queue->get($jobId);

        if (!$job) {
            return;
        }

        switch ($job['status']) {

            case 'pending_mtproto':
                self::resolveFromMtProto($job, $queue);
                break;

            case 'mtproto_downloaded':
                self::relayToUser($job, $queue);
                break;

            default:
                // done / failed / unknown
                break;
        }
    }

    private static function resolveFromMtProto(array $job, PendingQueue $queue): void
    {
        try {
            $client = MtProtoClient::instance();

            $media = $client->findMediaByMarker(
                $job['mt_forwarded_mid'],
                $job['mt_receiver']
            );

            if (!$media) {
                return; // دفعه بعد ادامه می‌ده
            }

            $path = TmpPaths::downloadPath($job['job_id'], $job['name']);
            $url  = $client->download($media, $path);

            $queue->update($job['job_id'], [
                'status'     => 'mtproto_downloaded',
                'local_path' => $path,
                'public_url' => $url,
            ]);

        } catch (\Throwable $e) {
            Logger::error('mtworker_step_failed', [
                'job_id' => $job['job_id'],
                'error'  => $e->getMessage(),
            ]);
        }
    }

    private static function relayToUser(array $job, PendingQueue $queue): void
    {
        BotApi::sendFile(
            $job['user'],
            $job['public_url'],
            $job['name']
        );

        $queue->update($job['job_id'], [
            'status' => 'done',
        ]);
    }
}