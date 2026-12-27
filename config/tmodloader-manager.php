<?php

return [
    // UUIDs of the eggs this plugin may be used with. The default is the tModLoader egg of the Pelican repository.
    'eggs' => array_values(array_filter(array_map('trim', explode(',', (string) env('TMM_EGGS', '253b07ab-ce86-412c-a285-39c16ba6c62b'))))),
    // Only needed for the search and for lists that contain names instead of Workshop IDs.
    'steam_key' => (string) env('TMM_STEAM_KEY', ''),
];
