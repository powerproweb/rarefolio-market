/**
 * Cardano chain access through Koios (https://koios.rest).
 *
 * KOIOS_API_TOKEN is optional: without it Koios allows 5,000 requests a day
 * per server address. BLOCKFROST_NETWORK keeps its old name because the live
 * .env files and the PHP side read it.
 *
 * Every failed call throws. Mesh's own KoiosProvider returns an empty UTxO
 * list when Koios is down, which would show a funded wallet as empty.
 */
import { KoiosProvider, cst, type UTxO } from '@meshsdk/core';

const PAGE_SIZE  = 1000;   // Koios returns at most 1000 rows per call
const TIMEOUT_MS = 24_000;
const RETRY_WAITS_MS = [800, 2400];   // Koios sheds load with short 429 and 504 bursts

const HOSTS = { mainnet: 'api', preprod: 'preprod', preview: 'preview' } as const;
type Network = keyof typeof HOSTS;

export class KoiosError extends Error {
    constructor(message: string, public readonly status_code: number) {
        super(message);
        this.name = 'KoiosError';
    }
}

export function network(): Network {
    const name = (process.env.BLOCKFROST_NETWORK ?? 'preprod').trim();
    if (!(name in HOSTS)) throw new Error(`Unknown Cardano network: ${name}`);
    return name as Network;
}

function token(): string | undefined {
    return process.env.KOIOS_API_TOKEN?.trim() || undefined;
}

async function requestOnce(path: string, init: RequestInit = {}): Promise<any> {
    const auth = token();
    const headers: Record<string, string> = {
        Accept: 'application/json',
        ...(auth ? { Authorization: `Bearer ${auth}` } : {}),
        ...(init.headers as Record<string, string> | undefined),
    };
    const label = path.split('?')[0];
    let res: Response;
    try {
        res = await fetch(`https://${HOSTS[network()]}.koios.rest/api/v1/${path}`, {
            ...init,
            headers,
            signal: AbortSignal.timeout(TIMEOUT_MS),
        });
    } catch (e) {
        throw new KoiosError(`Koios unreachable for ${label}: ${(e as Error).message}`, 502);
    }
    const text = await res.text();
    if (!res.ok) throw new KoiosError(`Koios HTTP ${res.status} for ${label}: ${text.slice(0, 800)}`, res.status);
    try {
        return JSON.parse(text);
    } catch {
        throw new KoiosError(`Koios returned non-JSON for ${label}`, 502);
    }
}

/** For lookups only. A send must never be repeated automatically. */
async function request(path: string, init: RequestInit = {}): Promise<any> {
    for (let attempt = 0; ; attempt++) {
        try {
            return await requestOnce(path, init);
        } catch (e) {
            const wait = RETRY_WAITS_MS[attempt];
            const busy = e instanceof KoiosError && [429, 502, 503, 504].includes(e.status_code);
            if (!busy || wait === undefined) throw e;
            await new Promise((done) => setTimeout(done, wait));
        }
    }
}

/** Reads every page. `order` must name a unique key, or pages can overlap. */
async function requestAll(path: string, order: string, body?: unknown): Promise<any[]> {
    const rows: any[] = [];
    const sep = path.includes('?') ? '&' : '?';
    for (let offset = 0; ; offset += PAGE_SIZE) {
        const page = await request(
            `${path}${sep}order=${order}&limit=${PAGE_SIZE}&offset=${offset}`,
            body === undefined ? {} : {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            },
        );
        if (!Array.isArray(page)) throw new KoiosError(`Koios returned no list for ${path.split('?')[0]}`, 502);
        rows.push(...page);
        if (page.length < PAGE_SIZE) return rows;
    }
}

/**
 * Accepts bech32 or the hex form CIP-30 wallets return. Koios answers an
 * unreadable or wrong-network address with an empty list, so check it here.
 */
export function toBech32(address: string): string {
    let parsed: string;
    try {
        parsed = cst.Address.fromString(address.trim().replace(/^0x/i, ''))!.toBech32();
    } catch {
        throw new Error('invalid Cardano address');
    }
    const wanted = network() === 'mainnet' ? 'addr1' : 'addr_test1';
    if (!parsed.startsWith(wanted)) throw new Error(`address is not on ${network()}`);
    return parsed;
}

class StrictKoiosProvider extends KoiosProvider {
    async fetchAddressUTxOs(address: string, asset?: string): Promise<UTxO[]> {
        const bech32 = toBech32(address);
        const rows = await requestAll('address_utxos', 'tx_hash.asc,tx_index.asc', {
            _addresses: [bech32],
            _extended:  true,
        });
        const utxos = rows.map((row) =>
            (this as any).toUTxO({ ...row, asset_list: row.asset_list ?? [] }, bech32) as UTxO);
        return asset === undefined
            ? utxos
            : utxos.filter((u) => u.output.amount.some((a) => a.unit === asset));
    }

    async submitTx(cborHex: string): Promise<string> {
        if (!/^([0-9a-f]{2})+$/i.test(cborHex)) throw new Error('signed transaction is not hex');
        const hash = await requestOnce('submittx', {
            method: 'POST',
            headers: { 'Content-Type': 'application/cbor' },
            body: Buffer.from(cborHex, 'hex'),
        });
        if (typeof hash !== 'string' || !/^[0-9a-f]{64}$/i.test(hash)) {
            throw new KoiosError('Koios accepted the transaction but returned no hash. Check the chain before sending again.', 502);
        }
        return hash;
    }
}

let provider: StrictKoiosProvider | null = null;

export function chainProvider(): StrictKoiosProvider {
    return provider ??= new StrictKoiosProvider(HOSTS[network()], token() as string);
}

export interface ChainAsset {
    policy_id:          string;
    asset_name:         string;
    fingerprint:        string;
    quantity:           string;
    minting_tx_hash:    string;
    mint_or_burn_count: number;
    onchain_metadata:   unknown;
    metadata:           unknown;
}

/** Null when the asset was never minted. */
export async function fetchAsset(unit: string): Promise<ChainAsset | null> {
    const policy = unit.slice(0, 56).toLowerCase();
    const name   = unit.slice(56).toLowerCase();
    const rows = await request('asset_info', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ _asset_list: [[policy, name]] }),
    });
    const row = Array.isArray(rows) ? rows[0] : null;
    if (!row) return null;
    const byName = row.minting_tx_metadata?.['721']?.[policy];
    return {
        policy_id:          row.policy_id,
        asset_name:         row.asset_name,
        fingerprint:        row.fingerprint,
        quantity:           String(row.total_supply),
        minting_tx_hash:    row.minting_tx_hash,
        mint_or_burn_count: Number(row.mint_cnt ?? 0) + Number(row.burn_cnt ?? 0),
        onchain_metadata:   byName?.[Buffer.from(name, 'hex').toString('utf8')] ?? byName?.[name] ?? null,
        metadata:           row.token_registry_metadata ?? null,
    };
}

/** Current holder of an NFT, or null when nobody holds it (burned). */
export async function fetchOwner(unit: string): Promise<string | null> {
    const policy = unit.slice(0, 56).toLowerCase();
    const name   = unit.slice(56).toLowerCase();
    const rows = await request(`asset_addresses?_asset_policy=${policy}&_asset_name=${name}&limit=8`);
    return rows.find((r: any) => Number(r.quantity) > 0)?.payment_address ?? null;
}

export async function fetchPolicyAssets(policyId: string): Promise<{ asset: string; quantity: string }[]> {
    const policy = policyId.toLowerCase();
    const rows = await requestAll(`policy_asset_list?_asset_policy=${policy}`, 'asset_name.asc');
    return rows.map((r) => ({ asset: policy + (r.asset_name ?? ''), quantity: String(r.total_supply) }));
}

/** unit to holder, for every asset under a policy. */
export async function fetchPolicyOwners(policyId: string): Promise<Map<string, string>> {
    const policy = policyId.toLowerCase();
    const rows = await requestAll(
        `policy_asset_addresses?_asset_policy=${policy}`, 'asset_name.asc,payment_address.asc');
    const owners = new Map<string, string>();
    for (const r of rows) {
        const unit = policy + (r.asset_name ?? '');
        if (Number(r.quantity) > 0 && !owners.has(unit)) owners.set(unit, r.payment_address);
    }
    return owners;
}
