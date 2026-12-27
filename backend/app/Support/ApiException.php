<?php

namespace App\Support;

use Exception;
use Illuminate\Http\JsonResponse;

/** An expected refusal with a stable code that the frontend can act on. */
class ApiException extends Exception
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true; // handled: do not write expected refusals to the error log
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
