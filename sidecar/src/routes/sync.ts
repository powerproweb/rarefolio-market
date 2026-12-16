/**
 * Ownership sync routes.
 *
 * PHP admin calls these to pull current on-chain ownership data from
 * Koios and update qd_tokens.current_owner_wallet.
 *
 * Routes:
 *   GET /sync/token/:unit   — unit = policy_id + asset_name_hex (concatenated)
 *   GET /sync/policy/:policyId — all assets under a policy
 */
import type { Express, Request, Response, NextFunction } from 'express';
import { fetchAsset, fetchOwner, fetchPolicyAssets, fetchPolicyOwners } from '../lib/koios.js';

export function mountSyncRoutes(app: Express): void {

    /**
     * GET /sync/token/:unit
     *
     * Looks up the current owner address for a single asset.
     * `unit` must be `policyId + assetNameHex` (56 + N hex chars).
     *
     * Response:
     *   {
     *     unit:          string,
     *     policy_id:     string,
     *     asset_name:    string,
     *     fingerprint:   string | null,
     *     current_owner: string | null,   // bech32 address or null if not found
     *     quantity:      string,
     *   }
     */
    app.get('/sync/token/:unit', async (req: Request, res: Response, next: NextFunction) => {
        try {
            const { unit } = req.params;
            if (!/^[0-9a-fA-F]{56,}$/.test(unit)) {
                return res.status(400).json({ error: 'invalid unit (expected policy_id + asset_name_hex, min 56 hex chars)' });
            }

            const asset = await fetchAsset(unit);
            if (!asset) {
                return res.status(404).json({ error: 'asset not found on chain' });
            }

            res.json({
                unit,
                policy_id:     asset.policy_id,
                asset_name:    asset.asset_name,
                fingerprint:   asset.fingerprint ?? null,
                current_owner: await fetchOwner(unit),
                quantity:      asset.quantity,
            });
        } catch (err) {
            next(err);
        }
    });

    /**
     * GET /sync/policy/:policyId
     *
     * Returns all assets under a policy with their current owners.
     * Useful for bulk reconciliation of an entire collection.
     *
     * Query params:
     *   page  (default 1)
     *   count (default 100, max 100)
     */
    app.get('/sync/policy/:policyId', async (req: Request, res: Response, next: NextFunction) => {
        try {
            const { policyId } = req.params;
            if (!/^[0-9a-fA-F]{56}$/.test(policyId)) {
                return res.status(400).json({ error: 'invalid policyId (must be 56 hex chars)' });
            }

            const page  = Math.max(1, Number(req.query.page  ?? 1));
            const count = Math.min(100, Math.max(1, Number(req.query.count ?? 100)));
            const assets = await fetchPolicyAssets(policyId);
            const owners = await fetchPolicyOwners(policyId);
            const results = assets.slice((page - 1) * count, page * count).map((a) => ({
                unit:          a.asset,
                quantity:      a.quantity,
                current_owner: owners.get(a.asset) ?? null,
            }));

            res.json({
                policy_id: policyId,
                page,
                count,
                total:     assets.length,
                assets:    results,
            });
        } catch (err) {
            next(err);
        }
    });
}
