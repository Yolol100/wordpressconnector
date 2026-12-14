// Separate scope for one inert, disposable text-file roundtrip. Not a generic write grant.
export const FILE_CANARY_SCOPE='sites:file-canary';
export const FILE_CANARY_ACTION='filesystem.canary.roundtrip';
export const FILE_CANARY_DOMAIN='webactueel/wordpress-outbound-file-canary/v1';
export const FILE_CANARY_ORIGINAL='Webactueel connector canary: original\n';
export const FILE_CANARY_CHANGED='Webactueel connector canary: changed\n';
export const canaryHex=value=>typeof value==='string'&&value.length===32&&/^[a-f0-9]+$/.test(value);
export const canaryPath=(path,consent)=>canaryHex(consent)&&typeof path==='string'&&
  path.length<=220&&path===path.trim()&&
  /^wp-content\/themes\/[A-Za-z0-9_-]{1,80}\/wpconnector-canary-[a-f0-9]{32}\.txt$/.test(path)&&
  path.endsWith('/wpconnector-canary-'+consent+'.txt');
