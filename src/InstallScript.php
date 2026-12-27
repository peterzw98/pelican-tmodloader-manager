<?php

namespace TmodLoaderManager;

use InvalidArgumentException;

/** The fixed script that downloads mods with SteamCMD and describes all mods of the server in a report. */
final class InstallScript
{
    /** Contains the libraries SteamCMD needs. The egg uses the same image. */
    public const IMAGE = 'ghcr.io/parkervcp/installers:debian';

    public const FOLDER = '.tmodloader-manager';

    /** For a request that arrives after its change was given up. It leaves the server as it is. */
    public const NOTHING = "#!/bin/bash\necho 'This change was cancelled'\nexit 0\n";

    /** @param  string[]  $ids */
    public static function render(string $nonce, array $ids): string
    {
        foreach ($ids as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
                throw new InvalidArgumentException('Invalid Workshop ID');
            }
        }
        if (!preg_match('/\A[0-9a-f-]{36}\z/', $nonce)) {
            throw new InvalidArgumentException('Invalid nonce');
        }

        return strtr(file_get_contents(__DIR__.'/install.sh'), ['@NONCE@' => $nonce, '@IDS@' => implode(' ', $ids)]);
    }
}
