"""Canonical dependency-free regression for expired management data cleanup."""
import itertools
import re
import sqlite3
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCHEMA = (ROOT / 'central-mcp/schema-outbound-management-execution.sql').read_text(encoding='utf-8')
SOURCE = (ROOT / 'central-mcp/src/outbound-management-execution.mjs').read_text(encoding='utf-8')
TABLE = re.search(r'CREATE TABLE IF NOT EXISTS outbound_management_execution_jobs [\s\S]+?\n\);', SCHEMA).group()
INDEX = re.search(r'CREATE INDEX IF NOT EXISTS outbound_management_execution_expiry[\s\S]+?;', SCHEMA).group()
QUERIES = re.findall(r'"(UPDATE outbound_management_execution_jobs SET state=CASE WHEN state=\'ready\' THEN \'cancelled\'[^"\n]+)"', SOURCE)
assert len(QUERIES) == 1, 'Expected exactly one expiry-scrub statement'
SQL = QUERIES[0]
PREDICATE = 'AND result_ciphertext IS NOT NULL'
assert SQL.endswith(PREDICATE), 'Expiry scrub must match the partial index'
REFERENCE = SQL[:-len(PREDICATE)] + 'AND (payload_ciphertext IS NOT NULL OR result_ciphertext IS NOT NULL)'


def fixture():
    db = sqlite3.connect(':memory:')
    db.execute('PRAGMA foreign_keys=ON')
    db.execute('CREATE TABLE outbound_management_read_grants (binding_id TEXT, epoch TEXT, PRIMARY KEY(binding_id,epoch))')
    db.executescript(TABLE + INDEX)
    epoch = 'a' * 64
    db.execute('INSERT INTO outbound_management_read_grants VALUES (?,?)', ('binding', epoch))
    columns = ('id,binding_id,epoch,origin,tenant_id,subject,site_id,domain,mode,request_id,'
               'expires_at,state,lease,deadline,payload_ciphertext,result_ciphertext,receipt,created_at')
    n = 0
    for origin, expiry, mode, state, payload, result, receipt in itertools.product(
        ('first', 'second'), (10, 11), ('preview', 'apply'),
        ('ready', 'complete', 'unknown', 'denied', 'cancelled', 'queued', 'dispatched'),
        (None, 'payload'), (None, 'result'), (None, 'receipt')
    ):
        lease, deadline = ('lease', 10) if state == 'dispatched' else (None, None)
        n += 1
        try:
            db.execute('INSERT INTO outbound_management_execution_jobs (' + columns + ') VALUES (' + ','.join('?' for _ in range(18)) + ')',
                       (f'{n:032d}', 'binding', epoch, origin, 'tenant', 'subject', 'site', 'settings', mode,
                        f'request-{n}', expiry, state, lease, deadline, payload, result, receipt, 0))
        except sqlite3.IntegrityError:
            continue  # Exclude states prohibited by the real table constraints.
    return db


def rows(db):
    return db.execute('SELECT * FROM outbound_management_execution_jobs ORDER BY id').fetchall()


def main():
    actual = fixture()
    expected = fixture()
    try:
        before = rows(actual)
        assert before == rows(expected) and before, 'Fixture must contain identical valid states'
        plan = actual.execute('EXPLAIN QUERY PLAN ' + SQL, ('first', 10)).fetchall()
        assert any('outbound_management_execution_expiry' in row[3] and 'expires_at<?' in row[3] for row in plan), plan
        changed = actual.execute(SQL, ('first', 10)).rowcount
        reference_changed = expected.execute(REFERENCE, ('first', 10)).rowcount
        after = rows(actual)
        assert changed == reference_changed and changed > 0
        assert after == rows(expected), 'Indexed cleanup changed retention semantics'
        assert len(after) == len(before), 'Cleanup must retain job rows'
        print(f'Outbound management expiry: {len(before)} valid rows, {changed} identical updates, partial index verified')
    finally:
        actual.close()
        expected.close()


if __name__ == '__main__':
    main()
