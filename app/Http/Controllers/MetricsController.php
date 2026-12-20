<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\WebhookMetrics;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    public function __invoke(WebhookMetrics $metrics): Response
    {
        return response($metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}
