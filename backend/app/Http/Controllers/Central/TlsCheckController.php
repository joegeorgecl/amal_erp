<?php

namespace App\Http\Controllers\Central;

use App\Models\Central\Domain;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The web server asks here, from inside the server only, whether an address is ours before it gets a certificate for it. */
class TlsCheckController
{
    public function __invoke(Request $request): Response
    {
        $domain = strtolower((string) $request->query('domain'));
        $ours = in_array($domain, config('tenancy.central_domains'), true)
            || Domain::where(['domain' => $domain, 'verification_status' => 'verified'])->exists();

        return response($ours ? 'yes' : 'no', $ours ? 200 : 404);
    }
}
