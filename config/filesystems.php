<?php

return [

    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // Boolean form required by this framework's FilesystemAdapter
            // (shouldServeSignedUrls(bool)); local artifacts are never
            // served over HTTP, so false preserves the desk's semantics.
            'serve' => false,
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'visibility' => 'public',
            'throw' => false,
        ],

        // ---------------------------------------------------------------------
        // Upload custody disks (ADDED — previously undeclared)
        // ---------------------------------------------------------------------
        //
        // UploadQuarantineService and UploadScanService resolve
        // Storage::disk('quarantine') and fall back to Storage::disk('private').
        // Neither name is a Laravel default, so with these two entries missing
        // every bank-slip upload and every KYC document upload threw
        // "Disk [quarantine] does not have a configured driver" the moment a
        // player pressed upload. RealMoneyTechnicalReadinessService::
        // checkUploadCustodyDisks() reports exactly this condition as a FAIL
        // once real money is open; declaring the disks is what clears it.
        //
        // Both are LOCAL, NEVER web-served ('serve' => false) and are kept off
        // the 'public' disk on purpose: a file that has not been malware-scanned
        // must not be reachable over HTTP. 'throw' => false matches the callers,
        // which test the boolean returned by putFileAs() and raise their own
        // domain exception.
        //
        // Production note: if you move these to an object store, keep the disk
        // names — the services address them by name — and keep them private.
        'quarantine' => [
            'driver' => 'local',
            'root' => storage_path('app/quarantine'),
            'serve' => false,
            'throw' => false,
        ],

        'private' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
        ],

    ],

];
