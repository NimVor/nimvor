<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\UsageReportService;
use NimVor\View\View;

/** Hosting → Usage report: each account's use against its plan, with a CSV download. */
final class UsageReportController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly UsageReportService $report)
    {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        return $this->render('reports/usage', ['report' => $this->report->build($this->user($request)), 'month' => gmdate('Y-m')]);
    }

    public function csv(Request $request): Response
    {
        $csv = $this->report->csv($this->report->build($this->user($request)));
        return Response::html($csv)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="usage-' . gmdate('Y-m-d') . '.csv"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }
}
