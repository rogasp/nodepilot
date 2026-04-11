<?php

use App\Http\Controllers\RuntimeTelemetryIngestController;
use Illuminate\Support\Facades\Route;

Route::post('/servers/{server:slug}/runtime-telemetry', RuntimeTelemetryIngestController::class)
    ->name('api.runtime-telemetry.ingest');
