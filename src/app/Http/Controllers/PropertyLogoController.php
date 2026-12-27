<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Property;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hotel's own logo (uploaded with its billing identity) for the staff screens. It takes no
 * property in the address: it always serves the property the user is working in.
 */
class PropertyLogoController extends Controller
{
    public function show(): Response
    {
        $property = Property::activeOrFail();
        $path = self::path($property);
        abort_if($path === null, 404);

        return Storage::disk(BillingIdentityController::LOGO_DISK)->response($path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** Address of the logo for the shared page props, versioned so a new upload shows at once. */
    public static function url(Property $property): ?string
    {
        $path = self::path($property);

        return $path === null ? null : '/property/logo?v=' . substr(sha1($path . '|' . $property->updated_at?->timestamp), 0, 10);
    }

    private static function path(Property $property): ?string
    {
        $path = $property->logo_path;

        return $path !== null && Storage::disk(BillingIdentityController::LOGO_DISK)->exists($path) ? $path : null;
    }
}
