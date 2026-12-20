<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\SharedTreeCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves one template screenshot from the shared tree.
 * The panel session is the same web guard as the rest of /admin.
 * Guests get 403. There is no public /login route on this app.
 */
class SharedTreePreviewController extends Controller
{
    public function __invoke(Request $request, string $name, SharedTreeCatalog $catalog): BinaryFileResponse
    {
        if ($request->user() === null) {
            abort(403);
        }

        $file = $catalog->templateThumbnailFile($name);
        if ($file === null) {
            abort(404);
        }

        return response()->file($file);
    }
}
