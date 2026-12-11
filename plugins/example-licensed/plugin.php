<?php

declare(strict_types=1);

use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Plugins\PluginContext;

/*
 * Example: a licensed plugin. NimVor does not let it be enabled until auth.php has accepted what the administrator typed in the
 * authentication form (see plugin.json "auth" and auth.php), so by the time this file runs the plugin is authenticated.
 * It then offers a "licensed" feature (a server report) and a settings page.
 */
return function (PluginContext $ctx): void {
    // The report is built from the agent's read-only system.info action.
    $report = static function () use ($ctx): array {
        try {
            $info = (array) $ctx->agent()->call('system.info');
        } catch (AgentException) {
            return [];
        }
        $sys = (array) ($info['system'] ?? []);
        return [
            'licensee' => $ctx->setting('licensee', ''),
            'generated_at' => gmdate('c'),
            'hostname' => $sys['hostname'] ?? '',
            'kernel' => $sys['kernel'] ?? '',
            'architecture' => $sys['architecture'] ?? '',
            'uptime_seconds' => (int) ($sys['uptime_seconds'] ?? 0),
            'agent_version' => $info['agent_version'] ?? '',
        ];
    };

    $ctx->route('GET', '/', function (Request $request) use ($ctx, $report): Response {
        $data = $report();
        if ($request->query('download') === '1') {
            $ctx->audit('report.download', ['host' => $data['hostname'] ?? '']);
            return Response::json($data)->withHeader('Content-Disposition', 'attachment; filename="server-report.json"');
        }
        return $ctx->render('index', ['report' => $data]);
    }, 'plugin.example-licensed.view');

    $ctx->route('GET', '/settings', function (Request $request) use ($ctx): Response {
        return $ctx->render('settings', ['licensee' => (string) $ctx->setting('licensee', '')]);
    }, 'plugin.example-licensed.edit');

    $ctx->route('POST', '/settings', function (Request $request) use ($ctx): Response {
        $licensee = mb_substr($request->string('licensee'), 0, 80);
        $ctx->setSetting('licensee', $licensee);
        $ctx->audit('settings.update', ['field' => 'licensee']);
        return Response::redirect('/plugins/example-licensed');
    }, 'plugin.example-licensed.edit');

    $ctx->nav('Licensed example', 'key', '/', 'plugin.example-licensed.view');
};
