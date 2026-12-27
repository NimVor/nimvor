<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Http\Response;
use NimVor\Services\ContainerBackupService;

/** Sends an application backup to the browser, piece by piece from the agent. */
trait ContainerBackupDownload
{
    /** @param array<string, mixed> $app */
    private function sendBackup(ContainerBackupService $backups, array $app, string $file, string $back): Response
    {
        try {
            [$first, $next] = $backups->download($app, $file);
        } catch (AgentException $e) {
            return $this->redirectWithError($back, $e->getMessage());
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $app['name'] . '-' . $file) ?: 'backup.tar.gz';
        return Response::stream(static function () use ($first, $next): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $chunk = $first;
            $offset = 0;
            while (true) {
                $bytes = base64_decode((string) ($chunk['data'] ?? ''), true) ?: '';
                echo $bytes;
                flush();
                $offset += strlen($bytes);
                if (!empty($chunk['eof']) || $bytes === '') {
                    break;
                }
                $chunk = $next($offset);
            }
        }, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) (int) ($first['size'] ?? 0),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
