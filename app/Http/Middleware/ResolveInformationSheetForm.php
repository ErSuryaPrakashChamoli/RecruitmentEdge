<?php

namespace App\Http\Middleware;

use App\Services\InformationSheets\InformationSheetForm;
use App\Services\InformationSheets\InformationSheetLinks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds whose information form a link opens, before the page or its validation needs it: the recruiter by the code in
 * the path, and with a key (?k=) the sheet that was sent to one person. A sheet whose time has run out stays closed until
 * the recruiter sends it again; a key that belongs to no sheet leaves the recruiter's own form. Runs inside the link's tenant (ResolveTenantFromRoute).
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

        if ($sheet !== null && $sheet->isOpen() && ! $sheet->linkWorks()) {
            return $request->expectsJson()
                ? response()->json(['message' => 'This link has expired. Ask your recruiter to send it again. Your answers stay on this device.'], 410)
                : response()->view('portal.form.closed', ['expiredFrom' => $recruiter->fullName()], 410);
        }

        app()->instance(InformationSheetForm::class, new InformationSheetForm($recruiter, $sheet));

        return $next($request);
    }
}
