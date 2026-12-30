<?php

/*
 * CardDAV client library for PHP ("PHP-CardDavClient").
 *
 * Copyright (c) 2020-2026 Michael Stilkerich <ms@mike2k.de>
 * Licensed under the MIT license. See COPYING file in the project root for details.
 */

declare(strict_types=1);

namespace MStilkerich\Tests\CardDavClient\Interop;

use MStilkerich\CardDavClient\AddressbookCollection;

/**
 * Tests the Sync service using the sync-collection REPORT, if supported by the server.
 */
final class SyncTest extends SyncTestBase
{
    protected function getSyncAddressbook(string $abookname): AddressbookCollection
    {
        return TestInfrastructureSrv::getAddressbook($abookname);
    }
}

// vim: ts=4:sw=4:expandtab:fenc=utf8:ff=unix:tw=120
