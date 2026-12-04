// Used only by the local runtime fixture. Run all cleanup steps even if one
// fails; an apparent assertion success must not hide process/cleanup failure.
export async function finishEnrollmentFixture({verified, steps, incomingExit, info, error}) {
  let failed = false;
  for (const [name, cleanup] of steps) {
    try { await cleanup(); }
    catch {
      failed = true;
      error('ENROLLMENT_CLEANUP_FAIL ' + name);
    }
  }
  if (!failed) info('ENROLLMENT_FIXTURE_REMOVED');
  if (!verified || failed) return 1;
  const exit = incomingExit();
  if (exit !== undefined && exit !== 0) {
    error('ENROLLMENT_RUNTIME_FAIL pre-existing process failure');
    return 1;
  }
  info('ENROLLMENT_RUNTIME_PASS');
  return 0;
}
