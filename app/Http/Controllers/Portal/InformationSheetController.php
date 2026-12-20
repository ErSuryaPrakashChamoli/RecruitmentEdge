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
        if ($form->sheet?->isOpen() === false) {
            return view('portal.form.done', ['form' => $form, 'already' => true]);
        }

        // A browser that kept an old copy would also keep its key, and the next person's form would count as a repeat. A form
        // sent back also carries what the candidate wrote.
        return response()->view('portal.form.show', ['form' => $form, 'submissionKey' => (string) Str::uuid()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function submit(SubmitInformationSheetRequest $request, InformationSheetForm $form, InformationSheetService $sheets): JsonResponse
    {
        $key = $request->validated('submission_key');

        // Already in: the same one once more after a lost reply, or another one that comes too late.
        if ($form->sheet?->isOpen() === false) {
            return $form->sheet->submission_key === $key ? $this->received($form) : response()->json(['message' => InformationSheetService::ALREADY_SENT], 409);
        }

        try {
            $sheets->submit($form->recruiter, $form->sheet, $request->answers(), $request->uploads(), $key);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $this->received($form);
    }

    public function done(InformationSheetForm $form): View
    {
        return view('portal.form.done', ['form' => $form, 'already' => false]);
    }

    /**
     * The same answer whatever became of it: never a hint that the contact details are already known (SEC-88-09).
     */
    private function received(InformationSheetForm $form): JsonResponse
    {
        return response()->json(['redirect' => route('portal.form.done', ['code' => $form->recruiter->form_code])], 201);
    }
}
