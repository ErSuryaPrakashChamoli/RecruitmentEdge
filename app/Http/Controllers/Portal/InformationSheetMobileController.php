<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Rules\MobileNumber;
use App\Services\InformationSheets\MobileVerification;
use App\Services\PhoneNumber;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The code texted to the mobile number on the information form (MobileVerification). Whose link it is has been found by
 * ResolveInformationSheetForm; the answers never say whether the number is already known (SEC-88-09).
 */
class InformationSheetMobileController extends Controller
{
    public function __construct(private readonly MobileVerification $verification)
    {
        // Without text messages there is nothing here.
        abort_unless($verification->isAvailable(), 404);
    }

    public function send(Request $request): JsonResponse
    {
        try {
            $proof = $this->verification->send($this->mobile($request));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return response()->json(['sent' => $proof === null, 'proof' => $proof]);
    }

    public function check(Request $request): JsonResponse
    {
        $mobile = $this->mobile($request);
        $proof = $this->verification->check($mobile, (string) preg_replace('/\D+/', '', (string) $request->validate(['code' => ['required', 'string', 'max:20']])['code']));

        return $proof === null
            ? response()->json(['message' => 'That code is not right, or it is no longer valid. Check it, or ask for a new one.'], 422)
            : response()->json(['proof' => $proof]);
    }

    private function mobile(Request $request): string
    {
        return (string) PhoneNumber::stored($request->validate(['mobile' => ['required', 'string', 'max:40', new MobileNumber]])['mobile']);
    }
}
