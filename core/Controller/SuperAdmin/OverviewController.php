<?php

declare(strict_types=1);

namespace Gfh\Core\Controller\SuperAdmin;

use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Support\SuperAdminPeriod;

/** Group Overview (/superadmin). Registry summary, recent audit activity, and consolidated financials (SA.1b, SA.3b-2). */
final class OverviewController extends SuperAdminPageController
{
    public function index(Request $request): Response
    {
        $staff = $this->authorize($request, 'overview', 'view');
        $rawPeriod = $request->input('period');
        $preset = is_string($rawPeriod) && trim($rawPeriod) !== ''
            ? $rawPeriod
            : SuperAdminPeriod::PRESET_LAST_30_DAYS;

        $overview = $this->services->superAdminOverview()->overview($staff, $preset);
        $financial = is_array($overview['financial'] ?? null) ? $overview['financial'] : [];
        $status = ($financial['valid'] ?? true) ? 200 : 422;

        return $this->render($request, $staff, 'overview', 'overview', [
            'counts' => $overview['counts'],
            'organizations' => $overview['organizations'],
            'recentActivity' => $overview['recent_activity'],
            'financial' => $financial,
        ], $status);
    }
}
