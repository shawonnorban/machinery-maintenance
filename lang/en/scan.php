<?php

declare(strict_types=1);

return [
    'scan' => 'Scan',
    'scanned_asset' => 'Scanned asset',
    'scanned_location' => 'Scanned location',
    'no_actions_title' => 'Nothing you can do here',
    'not_found_title' => "This code doesn't match any machine you can reach",
    'not_found_hint' => 'It may belong to a different company, or the label may be damaged. Ask your supervisor if this seems wrong.',
    'location_not_found_title' => "This code doesn't match any location you can reach",
    'location_not_found_hint' => 'It may belong to a different company, or the label may be damaged. Ask your supervisor if this seems wrong.',
    'machine_here_singular' => ':count machine here',
    'machines_here_plural' => ':count machines here',
    'what_would_you_like_to_do' => 'What would you like to do?',
    'view_asset' => 'View asset',
    'view_open_breakdown' => 'Open breakdown :number',
    'report_breakdown' => 'Report breakdown',
    'log_meter_reading' => 'Log meter reading',
    'transfer' => 'Transfer',
    'not_yet_available' => 'Not built yet',
    'no_actions' => 'You have no actions available on this asset.',
    'assets_here' => 'Assets at this location',
    'no_assets_here' => 'Nothing is recorded at this location',
    'no_assets_here_hint' => 'Either the location is empty, or an asset here has not been registered yet.',

    'labels' => 'Print labels',
    'label_sheet' => 'Label sheet',
    'print' => 'Print',
    'label_hint' => 'Print on adhesive stock. Minimum 20 mm square when printed; smaller will not scan reliably from an oily machine frame.',
    'label_truncated' => 'Showing the first 200 labels. Narrow the filter to print the rest.',
    'no_labels' => 'No assets to label',
    'no_labels_hint' => 'Register an asset first, or widen the filter.',

    'qr_token' => 'QR token',
    'regenerate_qr' => 'Regenerate QR',
    'regenerate_qr_confirm' => 'This invalidates the label currently stuck to the machine. It must be reprinted and replaced. Continue?',
    'qr_regenerated' => 'A new QR token was issued (:code). Reprint and replace the label on the machine.',
];
