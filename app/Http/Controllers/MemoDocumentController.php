<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Services\AccessLogger;
use App\Services\MemoDocument;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The generated activity memo and annexes as a PDF: shown in the browser to
 * preview, or downloaded. The Office of the CEO sees any memo, a Head of
 * Department only their own department's. Every copy is logged (CF-06).
 */
class MemoDocumentController extends Controller
{
    public function __invoke(Request $request, Activity $activity, MemoDocument $memo, AccessLogger $log): Response
    {
        // The Office of the CEO, the department's own Head, or (approved memos, read only) a Head the CEO instructed.
        abort_unless($activity->isReadableBy($request->user()), 403);

        $download = $request->boolean('download');
        $log->log($download ? AccessLogger::DOWNLOAD : AccessLogger::PRINT, $activity, ['document' => 'activity_memo']);

        $pdf = $memo->pdf($activity, $request->user());

        $response = $download ? $pdf->download($memo->filename($activity)) : $pdf->stream($memo->filename($activity));
        // Built fresh from the saved memo on every request; never kept by the browser or a proxy.
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }
}
