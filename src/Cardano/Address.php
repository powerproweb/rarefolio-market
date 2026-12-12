<?php
declare(strict_types=1);

namespace RareFolio\Cardano;

/**
 * Minimal Cardano address helpers for binding a payment to its sender.
 *
 * Accepts bech32 (addr1..., addr_test1...) or raw hex (what CIP-30 wallets
 * return). Only a shared PAYMENT credential proves who can spend an address.
 * A stake credential is public on chain, so anyone can pair it with their own
 * payment key; a stake-only match is never trusted as a delivery address.
 */
final class Address
{
    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    /** Raw address bytes, or null when the string is neither valid bech32 nor hex. */
    public static function bytes(string $addr): ?string
    {
        $addr = trim($addr);
        if ($addr === '') return null;
        if (preg_match('/^[0-9a-f]+$/i', $addr) && strlen($addr) % 2 === 0) {
            $bin = hex2bin($addr);
            return $bin === false ? null : $bin;
        }
        return self::bech32Bytes($addr);
    }

    /** True when both addresses are spendable by the same payment credential. */
    public static function samePaymentKey(string $a, string $b): bool
    {
        $ba = self::bytes($a);
        $bb = self::bytes($b);
        if ($ba === null || $bb === null) {
            // Byron (base58) or unknown form: only an exact match counts.
            return trim($a) !== '' && trim($a) === trim($b);
        }
        if ($ba === $bb) return true;
        // Shelley types 0..7 all carry a 28-byte payment credential after the header.
        if ((ord($ba[0]) >> 4) > 7 || (ord($bb[0]) >> 4) > 7 || strlen($ba) < 29 || strlen($bb) < 29) return false;
        return substr($ba, 1, 28) === substr($bb, 1, 28);
    }

    /** True when both are base addresses (types 0..3) with the same stake credential. */
    public static function sameStakeKey(string $a, string $b): bool
    {
        $ba = self::bytes($a);
        $bb = self::bytes($b);
        if ($ba === null || $bb === null || strlen($ba) < 57 || strlen($bb) < 57) return false;
        if ((ord($ba[0]) >> 4) > 3 || (ord($bb[0]) >> 4) > 3) return false;
        return substr($ba, 29, 28) === substr($bb, 29, 28);
    }

    /**
     * Where the NFT may be delivered for this payment tx (Blockfrost
     * /txs/{hash}/utxos shape), or null when the buyer's wallet did not pay.
     * A payment-key match returns $buyerAddr. A stake-only match (HD wallet,
     * other address index) returns the spent input's own address, never the
     * client-supplied one, so a mixed address built by a front-runner gains
     * nothing. Collateral and reference inputs are not spent payments.
     *
     * @param array<string,mixed> $txUtxos
     */
    public static function deliveryAddress(array $txUtxos, string $buyerAddr): ?string
    {
        $inputs = $txUtxos['inputs'] ?? [];
        if (!is_array($inputs)) return null;
        $spent = [];
        foreach ($inputs as $in) {
            if (!is_array($in)) continue;
            if (!empty($in['collateral']) || !empty($in['reference'])) continue;
            $addr = trim((string) ($in['address'] ?? ''));
            if ($addr !== '') $spent[] = $addr;
        }
        foreach ($spent as $addr) {
            if (self::samePaymentKey($addr, $buyerAddr)) return $buyerAddr;
        }
        foreach ($spent as $addr) {
            if (self::sameStakeKey($addr, $buyerAddr)) return $addr;
        }
        return null;
    }

    private static function bech32Bytes(string $addr): ?string
    {
        $addr = strtolower($addr);
        $pos = strrpos($addr, '1');
        if ($pos === false || $pos < 1 || strlen($addr) - $pos - 1 < 6) return null;
        $hrp = substr($addr, 0, $pos);
        if (!str_starts_with($hrp, 'addr')) return null;

        $data = [];
        for ($i = $pos + 1, $n = strlen($addr); $i < $n; $i++) {
            $v = strpos(self::CHARSET, $addr[$i]);
            if ($v === false) return null;
            $data[] = $v;
        }
        if (self::polymod(array_merge(self::hrpExpand($hrp), $data)) !== 1) return null;

        // 5-bit groups (minus the 6-char checksum) to bytes.
        $acc = 0; $bits = 0; $out = '';
        foreach (array_slice($data, 0, -6) as $v) {
            $acc = ($acc << 5) | $v;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($acc >> $bits) & 0xff);
            }
        }
        return $out === '' ? null : $out;
    }

    /** @return list<int> */
    private static function hrpExpand(string $hrp): array
    {
        $hi = []; $lo = [];
        foreach (str_split($hrp) as $c) {
            $hi[] = ord($c) >> 5;
            $lo[] = ord($c) & 31;
        }
        return array_merge($hi, [0], $lo);
    }

    /** @param list<int> $values */
    private static function polymod(array $values): int
    {
        $gen = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
        $chk = 1;
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1ffffff) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) $chk ^= $gen[$i];
            }
        }
        return $chk;
    }
}
