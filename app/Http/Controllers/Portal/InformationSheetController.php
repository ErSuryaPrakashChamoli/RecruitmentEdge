<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\SubmitInformationSheetRequest;
use App\Services\InformationSheets\InformationSheetForm;
use App\Services\InformationSheets\InformationSheetService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The information sheet a candidate opens from their recruiter's link, without signing in. ResolveInformationSheetForm
 * has already found whose link it is.
 */
class InformationSheetController extends Controller
{
    public function show(Request $request, InformationSheetForm $form): View|Response
    {
        if ($form->sheet?->submitted_at !== null) {
            return view('portal.form.done', ['form' => $form, 'already' => true]);
        }

        // A browser that kept an old copy would also keep its key, and the next person's form would count as a repeat.
        return response()->view('portal.form.show', ['form' => $form, 'submissionKey' => (string) Str::uuid()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function submit(SubmitInformationSheetRequest $request, InformationSheetForm $form, InformationSheetService $sheets): JsonResponse
    {
        try {
            $sheets->submit(
                $form->recruiter,
                $form->sheet,
                $request->answers(),
                ['photo' => $request->file('photo'), 'signature' => $request->file('signature'), 'resume' => $request->file('resume')],
                $request->validated('submission_key'),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        // The same answer whatever became of it: never a hint that the contact details are already known (SEC-88-09).
        return response()->json(['redirect' => route('portal.form.done', ['code' => $form->recruiter->form_code])], 201);
    }

    public function done(InformationSheetForm $form): View
    {
        return view('portal.form.done', ['form' => $form, 'already' => false]);
    }
}
