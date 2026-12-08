<?php
declare(strict_types=1);

namespace RareFolio;

/**
 * Purchase kill switch.
 *
 * Blockfrost (the Cardano chain provider) is shutting down, so its keys were
 * pulled from the live .env files on 2026-12-08 and buying is off until a
 * replacement provider is wired in. Flip PURCHASES_PAUSED to false only then.
 */
final class Sales
{
    public const PURCHASES_PAUSED = true;

    public const PAUSED_MESSAGE =
        'Purchases are paused while we move to a new blockchain provider. Please check back soon.';
}
