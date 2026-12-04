// Private SQLite adapter for the shared read registry. No database path is
// accepted from MCP. The operator opens an independently protected database;
// this facade allows only SELECT queries and has no write/batch API.
export function createSqliteReadRegistry(db) {
  if (!db || typeof db.prepare !== 'function') throw new Error('Private SQLite connection required');
  return Object.freeze({
    prepare(sql) {
      if (typeof sql !== 'string' || !/^\s*SELECT\s/i.test(sql) || sql.includes(';')) throw new Error('Read-only registry');
      const statement = db.prepare(sql);
      return Object.freeze({
        bind(...params) {
          if (params.length > 4 || params.some(v => typeof v !== 'string')) throw new Error('Invalid registry parameters');
          return Object.freeze({
            async all() { return {success: true, results: statement.all(...params)}; },
          });
        },
      });
    },
  });
}
