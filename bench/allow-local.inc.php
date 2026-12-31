<?php

/**
 * Benchmark-only rcmcarddav configuration.
 * Loaded by bench/bootstrap.php in place of the plugin's config.inc.php.
 *
 * - allowed_internal_hosts: the default host policy blocks connections to internal/private
 *   addresses; the benchmark servers run on 127.0.0.1.
 * - pwstore_scheme: the default 'encrypted' scheme needs a Roundcube des_key, which is not
 *   available in the CLI benchmark environment; store credentials plaintext instead.
 */

$prefs = [];
$prefs['_GLOBAL']['allowed_internal_hosts'] = ['127.0.0.1'];
$prefs['_GLOBAL']['pwstore_scheme'] = 'plain';