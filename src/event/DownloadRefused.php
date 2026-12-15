<?php
/*
 * This file is part of the Digital Goods plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\digitalgoods\event;

use mindstellar\event\Event;

/**
 * The download route refused a file. A listener that calls hide() makes the route answer 404, as for a key with no file.
 */
final class DownloadRefused extends Event
{
    private bool $hidden = false;

    /**
     * @param array<string,mixed> $file the file's row
     */
    public function __construct(private int $itemId, private int $userId, private array $file)
    {
    }

    public function itemId(): int
    {
        return $this->itemId;
    }

    /** 0 for a visitor who is not signed in. */
    public function userId(): int
    {
        return $this->userId;
    }

    /** @return array<string,mixed> */
    public function file(): array
    {
        return $this->file;
    }

    public function hide(): void
    {
        $this->hidden = true;
    }

    public function hidden(): bool
    {
        return $this->hidden;
    }
}
