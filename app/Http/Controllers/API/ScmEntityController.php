<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Scm\EntityCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use Throwable;

class ScmEntityController extends Controller
{
    public function store(Request $request, EntityCreationService $service): JsonResponse
    {
        try {
            $result = $service->create($request->all());
        } catch (Throwable $e) {
            Log::error('SCM entity creation failed', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to complete the SCM request. Please contact support.',
                'data' => null,
            ], 500);
        }

        $success = $result['status'] === 'Success';
        $message = implode('; ', $result['remarks']);

        // The SP reports DB errors as "System Error - ..." remarks; those are server faults, not bad input.
        $isSystemError = Str::contains($message, 'System Error');

        return response()->json([
            'success' => $success,
            'message' => $message,
            'data' => $success ? $result['ids'] : null,
        ], $success ? 200 : ($isSystemError ? 500 : 422));
    }
}