<?php

declare(strict_types=1);

namespace Gfh\Core\Controller\SuperAdmin;

use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;

/** Consolidated Reports (/superadmin/reports). Reads org_contract views across active organizations (SA.3b-2). */
final class ReportsController extends SuperAdminPageController
{
    public function index(Request $request): Response
    {
        $staff = $this->authorize($request, 'consolidated_reports', 'view');
        $report = $this->services->superAdminReports()->report($staff, $request->query());
        $status = ($report['valid'] ?? true) ? 200 : 422;

        return $this->render($request, $staff, 'consolidated_reports', 'reports', [
            'report' => $report,
        ], $status);
    }
}
