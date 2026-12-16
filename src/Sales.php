<?php
declare(strict_types=1);

namespace RareFolio;

/**
 * Purchase kill switch.
 *
 * Buying was turned off on 2026-12-08, when Blockfrost announced it was closing.
 * Koios replaced it on 2026-12-16. Buying stays off until the owner says to
 * reopen it, and a real test purchase has been made first.
 */
final class Sales
{
    public const PURCHASES_PAUSED = true;

    public const PAUSED_MESSAGE =
        'Purchases are paused while we move to a new blockchain provider. Please check back soon.';
}
