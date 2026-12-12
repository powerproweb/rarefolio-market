/**
 * RareFolio Cardano sidecar  —  Phase 2
 *
 * Routes:
 *   GET  /health                  liveness probe
 *   GET  /asset/:unit             Blockfrost asset lookup + CIP-25 metadata
 *   GET  /policy/:policyId/assets all assets under a policy
 *   POST /mint/prepare            build + sign a real Cardano minting tx
 *   POST /mint/submit             submit a signed tx CBOR via Blockfrost
 *   GET  /mint/policy-id          derive policy ID from POLICY_MNEMONIC
 *   GET  /sync/token/:unit        current owner lookup for a single asset
 *   GET  /sync/policy/:policyId   bulk ownership sync for a full policy
 *   GET  /companion/treasury/:envKey/balance companion treasury balance
 *   GET  /companion/treasury/:envKey/unit/:unit/balance companion treasury unit balance
 *   POST /companion/transfer      transfer companion asset from treasury
 *   POST /companion/transfer-paired transfer NFT + companion together from treasury
 *   POST /auth/verify-signature   verify CIP-30 signData payload
 *   POST /auth/reward-address     derive reward/stake address
 *   GET  /handle/:handle          ADA Handle -> address resolution
 */
import 'dotenv/config';
import { timingSafeEqual } from 'node:crypto';
import express from 'express';
import { mountMintRoutes }    from './routes/mint.js';
import { mountAssetRoutes }   from './routes/asset.js';
import { mountHandleRoutes }  from './routes/handle.js';
import { mountSyncRoutes }    from './routes/sync.js';
import { mountSweepRoutes }   from './routes/sweep.js';
import { mountCompanionRoutes } from './routes/companion.js';
import { mountWebhookRoutes } from './routes/webhook.js';
import { mountPaymentRoutes } from './routes/payment.js';
import { mountAuthRoutes }    from './routes/auth.js';

const VERSION = '0.2.0';

const app = express();

app.get('/health', (_req, res) => {
    const policyConfigured = Boolean(process.env.POLICY_MNEMONIC?.trim());
    res.json({
        ok:               true,
        service:          'rarefolio-sidecar',
        version:          VERSION,
        network:          process.env.BLOCKFROST_NETWORK ?? 'preprod',
        policy_ready:     policyConfigured,
    });
});

// Webhook route parses its own raw body for the HMAC check, so it must be
// mounted before express.json() consumes the stream. It authenticates with
// the Blockfrost signature, not the shared secret.
mountWebhookRoutes(app);

// Every other route signs or reads custody/treasury state: require the shared
// secret the PHP side sends. Unset secret = refuse everything (fail closed).
app.use((req: express.Request, res: express.Response, next: express.NextFunction) => {
    const secret = process.env.SIDECAR_SHARED_SECRET?.trim() ?? '';
    if (secret === '') {
        return res.status(503).json({ error: 'sidecar shared secret not configured' });
    }
    const got  = Buffer.from(String(req.headers['x-sidecar-secret'] ?? ''), 'utf8');
    const want = Buffer.from(secret, 'utf8');
    if (got.length !== want.length || !timingSafeEqual(got, want)) {
        return res.status(401).json({ error: 'unauthorized' });
    }
    next();
});
app.use(express.json({ limit: '512kb' }));

mountAssetRoutes(app);
mountMintRoutes(app);
mountSyncRoutes(app);
mountSweepRoutes(app);
mountCompanionRoutes(app);
mountPaymentRoutes(app);
mountAuthRoutes(app);
mountHandleRoutes(app);

// Generic 404
app.use((_req, res) => res.status(404).json({ error: 'Not found' }));

// Generic error handler
// eslint-disable-next-line @typescript-eslint/no-unused-vars
app.use((err: Error, _req: express.Request, res: express.Response, _next: express.NextFunction) => {
    console.error('[sidecar] unhandled:', err);
    res.status(500).json({ error: err.message ?? 'Internal error' });
});

const port = Number(process.env.PORT ?? 4000);
// Loopback only: PHP on the same host is the only intended caller.
app.listen(port, '127.0.0.1', () => {
    console.log(`[sidecar] listening on http://127.0.0.1:${port}`);
    console.log(`[sidecar] network=${process.env.BLOCKFROST_NETWORK ?? 'preprod'}`);
    if (!process.env.BLOCKFROST_API_KEY) {
        console.warn('[sidecar] WARNING: BLOCKFROST_API_KEY is not set — calls will fail.');
    }
});
