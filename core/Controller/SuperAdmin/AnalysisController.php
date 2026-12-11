<?php

declare(strict_types=1);

namespace Gfh\Core\Controller\SuperAdmin;

use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;

/**
 * Super Admin OLAP Analysis (/superadmin/analysis) and its JSON/CSV endpoints.
 */
final class AnalysisController extends SuperAdminPageController
{
    public function index(Request $request): Response
    {
        $staff = $this->authorize($request, 'consolidated_reports', 'view');

        return $this->render($request, $staff, 'consolidated_reports', 'analysis', [
            'apiBase' => $request->basePath() . '/superadmin/api/analysis',
            'assetsBase' => $request->basePath() . '/assets/olap',
        ]);
    }

    public function api(Request $request): Response
    {
        $staff = $this->authorize($request, 'consolidated_reports', 'view');

        return $this->services->olapHost()->handleApi(
            $this->services->olapHost()->groupApi(),
            $request,
            $staff,
            null,
            false,
        );
    }

    public function export(Request $request): Response
    {
        $staff = $this->authorize($request, 'consolidated_reports', 'view');

        return $this->services->olapHost()->handleApi(
            $this->services->olapHost()->groupApi(),
            $request,
            $staff,
            null,
            true,
        );
    }
}
