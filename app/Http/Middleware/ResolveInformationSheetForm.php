<?php

namespace App\Http\Middleware;

use App\Services\InformationSheets\InformationSheetForm;
use App\Services\InformationSheets\InformationSheetLinks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds whose information form a link opens, before the page or its validation needs it: the recruiter by the code in
 * the path, and with a key (?k=) the sheet that was sent to one person. A key that has run out is ignored, so the
 * candidate still has the recruiter's own form. Runs inside the link's tenant (ResolveTenantFromRoute).
 */
class ResolveInformationSheetForm
{
    public function __construct(private readonly InformationSheetLinks $links) {}

    public function handle(Request $request, Closure $next): Response
    {
        $recruiter = $this->links->recruiter((string) $request->route('code'));

        if ($recruiter === null) {
            return response()->view('portal.form.closed', status: 404);
        }

        $sheet = $this->links->sheet($recruiter, is_string($request->query('k')) ? $request->query('k') : null);
        $usable = $sheet !== null && ($sheet->submitted_at !== null || $sheet->expires_at->isFuture());

        app()->instance(InformationSheetForm::class, new InformationSheetForm($recruiter, $usable ? $sheet : null));

        return $next($request);
    }
}
