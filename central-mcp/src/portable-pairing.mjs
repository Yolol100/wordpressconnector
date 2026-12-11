// Private enrollment composition only. Never mount reserve/complete as an
// MCP tool or expose this database adapter to untrusted SQL or request data.
import { createSitePairing } from './pairing-challenge.mjs';

function createPairingDb(db) {
  if (!db || typeof db.prepare !== 'function' || typeof db.exec !== 'function') {
    throw new Error('Private SQLite connection required');
  }
  // Bound statements are private capabilities minted by this adapter. Batch
  // accepts only those objects, not caller-supplied SQL or arbitrary functions.
  const owned = new WeakMap();
  const writeKinds = [
    /^INSERT INTO central_sites\s/i,
    /^INSERT INTO central_pairing_challenges\s/i,
    /^INSERT INTO central_site_grants\s/i,
    /^UPDATE central_sites SET\s/i,
    /^UPDATE central_pairing_challenges SET\s/i,
  ];
  return Object.freeze({
    prepare(sql) {
      if (typeof sql !== 'string' || sql.length > 16384 || sql.includes(';')) throw new Error('Invalid pairing statement');
      const normalized = sql.trim();
      const read = /^SELECT\s/i.test(normalized);
      const kind = writeKinds.findIndex(pattern => pattern.test(normalized));
      if (!read && (kind < 0 || !/\bRETURNING\s+(?:id AS )?site_id$/i.test(normalized))) {
        throw new Error('Invalid pairing statement');
      }
      const statement = db.prepare(normalized);
      return Object.freeze({
        bind(...params) {
          if (params.length > 20 || params.some(v => typeof v !== 'string' && !Number.isSafeInteger(v))) {
            throw new Error('Invalid pairing parameters');
          }
          const bound = Object.freeze({
            async first() {
              if (!read) throw new Error('Read-only first');
              return statement.get(...params) ?? null;
            },
          });
          owned.set(bound,{kind, read, statement, params});
          return bound;
        },
      });
    },
    async batch(statements) {
      if (!Array.isArray(statements) || ![2,3].includes(statements.length)) throw new Error('Invalid pairing batch');
      const batch = statements.map(s=>owned.get(s));
      const expected = batch.length===2 ? [0,1] : [2,3,4];
      if (batch.some((s,i)=>!s || s.read || s.kind!==expected[i])) throw new Error('Invalid pairing batch');
      // No awaits while holding the write transaction. Return cardinality is
      // checked before commit, including the no-op challenge case.
      db.exec('BEGIN IMMEDIATE');
      try {
        const results = batch.map(({statement,params})=>statement.all(...params));
        let siteId;
        for (let i=0;i<results.length;i++) {
          const rows=results[i];
          const optional = batch.length===2 && i===0;
          if (rows.length !== 1 && !(optional && rows.length===0)) throw new Error('Pairing batch returned invalid result');
          if (rows.length===1) {
            if (typeof rows[0].site_id!=='string' || (siteId!==undefined && rows[0].site_id!==siteId)) throw new Error('Pairing batch identity mismatch');
            siteId=rows[0].site_id;
          }
        }
        db.exec('COMMIT');
        return results.map(rows=>({success:true,results:rows}));
      } catch (error) {
        db.exec('ROLLBACK');
        throw error;
      }
    },
  });
}

// The caller must be an independently authenticated PRIVATE browser/owner
// controller. actorInput comes from that controller, NOT an HTTP/MCP body.
// verifyOwner must independently verify exact site consent, staging origin
// and native read credential; a successful presence request is insufficient.
export function createPortablePairing({db, verifyOwner, now, cryptoProvider} = {}) {
  return createSitePairing({db:createPairingDb(db),verifyOwner,now,cryptoProvider});
}
