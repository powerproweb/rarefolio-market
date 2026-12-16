<?php
declare(strict_types=1);

namespace RareFolio\Koios;

use RareFolio\Config;
use RuntimeException;

/**
 * Read-only Cardano lookups through Koios (https://koios.rest).
 *
 * KOIOS_API_TOKEN is optional: without it Koios allows 5,000 requests a day per
 * server address. BLOCKFROST_NETWORK keeps its old name because the live .env
 * files and the sidecar read it.
 */
final class Client
{
    /** Koios sheds load with short 429 and 504 bursts. */
    private const RETRY_WAITS_MS = [800, 2400];

    private string $baseUrl;
    private string $token;

    public function __construct(?string $network = null)
    {
        $network = $network ?? (string) Config::get('BLOCKFROST_NETWORK', 'preprod');
        $this->token   = trim((string) Config::get('KOIOS_API_TOKEN', ''));
        $this->baseUrl = match ($network) {
            'mainnet' => 'https://api.koios.rest/api/v1',
            'preprod' => 'https://preprod.koios.rest/api/v1',
            'preview' => 'https://preview.koios.rest/api/v1',
            default   => throw new RuntimeException("Unknown Cardano network: $network"),
        };
    }

    /**
     * Fetch a single asset by its `unit` (policy_id . asset_name_hex).
     *
     * @return array<string,mixed>|null  null if it was never minted
     */
    public function asset(string $unit): ?array
    {
        [$policy, $name] = self::splitUnit($unit);
        $row = $this->call('/asset_info', ['_asset_list' => [[$policy, $name]]])[0] ?? null;
        if (!is_array($row)) return null;
        return $row + [
            'asset'    => $policy . $name,
            'quantity' => (string) ($row['total_supply'] ?? '0'),
        ];
    }

    /**
     * @return array<int,array{asset:string,quantity:string}>
     */
    public function assetsByPolicy(string $policyId, int $page = 1, int $count = 100): array
    {
        [$policy] = self::splitUnit($policyId);
        $rows = $this->call(sprintf(
            '/policy_asset_list?_asset_policy=%s&order=asset_name.asc&limit=%d&offset=%d',
            $policy, $count, max(0, $page - 1) * $count
        ));
        return array_map(static fn(array $r): array => [
            'asset'    => $policy . (string) ($r['asset_name'] ?? ''),
            'quantity' => (string) ($r['total_supply'] ?? '0'),
        ], $rows);
    }

    /**
     * Current holder addresses for an asset (one for an NFT).
     *
     * @return array<int,array{address:string,quantity:string}>
     */
    public function assetAddresses(string $unit): array
    {
        [$policy, $name] = self::splitUnit($unit);
        $rows = $this->call("/asset_addresses?_asset_policy=$policy&_asset_name=$name");
        return array_map(static fn(array $r): array => [
            'address'  => (string) ($r['payment_address'] ?? ''),
            'quantity' => (string) ($r['quantity'] ?? '0'),
        ], $rows);
    }

    /**
     * Return the single owning bech32 address for an NFT, or null if not held/burned.
     */
    public function currentOwner(string $unit): ?string
    {
        foreach ($this->assetAddresses($unit) as $row) {
            if ((int) $row['quantity'] > 0 && $row['address'] !== '') {
                return $row['address'];
            }
        }
        return null;
    }

    /**
     * Look up a transaction; null until it is in a block.
     *
     * @return array<string,mixed>|null
     */
    public function tx(string $txHash): ?array
    {
        return $this->txInfo($txHash, false);
    }

    /**
     * What a transaction spent and paid, for payment verification. `inputs`
     * holds only inputs that were really spent: Koios lists collateral and
     * reference inputs separately.
     *
     * @return array{inputs:list<array<string,mixed>>,outputs:list<array<string,mixed>>}|null
     */
    public function txUtxos(string $txHash): ?array
    {
        $tx = $this->txInfo($txHash, true);
        if ($tx === null) return null;

        // A transaction whose contract failed is in a block but paid nobody.
        foreach ($tx['plutus_contracts'] ?? [] as $contract) {
            if (($contract['valid_contract'] ?? true) === false) {
                return ['inputs' => [], 'outputs' => []];
            }
        }
        return [
            'inputs'  => array_map(self::txSide(...), array_values($tx['inputs'] ?? [])),
            'outputs' => array_map(self::txSide(...), array_values($tx['outputs'] ?? [])),
        ];
    }

    /**
     * Total of each unit held at an address.
     *
     * @return array<string,int> unit => quantity
     */
    public function addressAmounts(string $address): array
    {
        $totals = [];
        $limit = 1000; // Koios returns at most 1000 rows per call
        for ($offset = 0; ; $offset += $limit) {
            $rows = $this->call(
                "/address_utxos?order=tx_hash.asc,tx_index.asc&limit=$limit&offset=$offset",
                ['_addresses' => [$address], '_extended' => true]
            );
            foreach ($rows as $row) {
                foreach (self::amounts($row) as $a) {
                    $totals[$a['unit']] = ($totals[$a['unit']] ?? 0) + (int) $a['quantity'];
                }
            }
            if (count($rows) < $limit) return $totals;
        }
    }

    /** @return array<string,mixed>|null */
    private function txInfo(string $txHash, bool $full): ?array
    {
        $txHash = strtolower(trim($txHash));
        if (!preg_match('/^[0-9a-f]{64}$/', $txHash)) return null;
        $row = $this->call('/tx_info', [
            '_tx_hashes' => [$txHash],
            '_inputs'    => $full,
            '_assets'    => $full,
            '_scripts'   => $full,
        ])[0] ?? null;
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $side
     * @return array<string,mixed>
     */
    private static function txSide(array $side): array
    {
        return [
            'address'      => (string) ($side['payment_addr']['bech32'] ?? ''),
            'tx_hash'      => (string) ($side['tx_hash'] ?? ''),
            'output_index' => (int) ($side['tx_index'] ?? 0),
            'amount'       => self::amounts($side),
        ];
    }

    /**
     * @param array<string,mixed> $utxo
     * @return list<array{unit:string,quantity:string}>
     */
    private static function amounts(array $utxo): array
    {
        $out = [['unit' => 'lovelace', 'quantity' => (string) ($utxo['value'] ?? '0')]];
        foreach ($utxo['asset_list'] ?? [] as $a) {
            $out[] = [
                'unit'     => (string) ($a['policy_id'] ?? '') . (string) ($a['asset_name'] ?? ''),
                'quantity' => (string) ($a['quantity'] ?? '0'),
            ];
        }
        return $out;
    }

    /** @return array{0:string,1:string} policy id, asset name hex */
    private static function splitUnit(string $unit): array
    {
        $unit = strtolower(trim($unit));
        if (!preg_match('/^[0-9a-f]{56,}$/', $unit)) {
            throw new RuntimeException('unit must be hex policy_id + asset_name_hex');
        }
        return [substr($unit, 0, 56), substr($unit, 56)];
    }

    /**
     * GET, or POST when $body is given. Any failure throws, so an outage is
     * never read as "not found".
     *
     * @param array<string,mixed>|null $body
     * @return array<int,mixed>
     */
    private function call(string $path, ?array $body = null): array
    {
        $headers = ['Accept: application/json'];
        if ($this->token !== '') $headers[] = 'Authorization: Bearer ' . $this->token;

        $ch = curl_init($this->baseUrl . $path);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 16];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($ch, $options + [CURLOPT_HTTPHEADER => $headers]);
        for ($attempt = 0; ; $attempt++) {
            $response = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (!in_array($code, [429, 502, 503, 504], true) || !isset(self::RETRY_WAITS_MS[$attempt])) break;
            usleep(self::RETRY_WAITS_MS[$attempt] * 1000);
        }
        $err  = curl_error($ch);
        curl_close($ch);

        $label = strtok($path, '?');
        if ($response === false) {
            throw new RuntimeException("Koios unreachable for $label: $err");
        }
        if ($code !== 200) {
            throw new RuntimeException("Koios HTTP $code for $label: " . substr((string) $response, 0, 800));
        }
        $decoded = json_decode((string) $response, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new RuntimeException("Koios returned an unexpected answer for $label");
        }
        return $decoded;
    }
}
