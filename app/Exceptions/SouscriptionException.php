<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;


class SouscriptionException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $this->getMessage()], 422);
    }
}