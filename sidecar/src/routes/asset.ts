import type { Express, Request, Response, NextFunction } from 'express';
import { fetchAsset, fetchOwner, fetchPolicyAssets } from '../lib/koios.js';

export function mountAssetRoutes(app: Express): void {
    /**
     * GET /asset/:unit
     *   where :unit = policy_id + asset_name_hex (concatenated hex string)
     *
     * Returns the on-chain asset record plus current owner address.
     */
    app.get('/asset/:unit', async (req: Request, res: Response, next: NextFunction) => {
        try {
            const { unit } = req.params;
            if (!/^[0-9a-fA-F]{56,}$/.test(unit)) {
                return res.status(400).json({ error: 'invalid unit (expected hex of >=56 chars)' });
            }

            const asset = await fetchAsset(unit);
            if (!asset) return res.status(404).json({ error: 'asset not found' });

            res.json({
                unit,
                ...asset,
                current_owner: await fetchOwner(unit),
            });
        } catch (err) {
            next(err);
        }
    });

    /**
     * GET /policy/:policyId/assets?page=1&count=100
     */
    app.get('/policy/:policyId/assets', async (req, res, next) => {
        try {
            const { policyId } = req.params;
            if (!/^[0-9a-fA-F]{56}$/.test(policyId)) {
                return res.status(400).json({ error: 'invalid policyId (must be 56 hex chars)' });
            }
            const page  = Number(req.query.page  ?? 1);
            const count = Number(req.query.count ?? 100);
            const assets = await fetchPolicyAssets(policyId);
            // crude in-memory pagination
            const start = (page - 1) * count;
            res.json({ policy_id: policyId, page, count, assets: assets.slice(start, start + count) });
        } catch (err) {
            next(err);
        }
    });
}
