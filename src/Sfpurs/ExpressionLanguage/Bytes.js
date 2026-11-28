// O(1) UTF-8 byte primitives for official PureScript JS target,
// matching Bytes.go and Bytes.php semantics (including UTF-8 byte offsets).

// 2-slot cache so short tokens never evict the main expression buffer.
let longStr = "";
let longBuf = null; // null => pure ASCII
let shortStr = "";
let shortBuf = null;

function checkAscii(s) {
  for (let i = 0; i < s.length; i++) {
    if (s.charCodeAt(i) > 0x7f) return false;
  }
  return true;
}

function getBuf(s) {
  if (s === longStr) return longBuf;
  if (s === shortStr) return shortBuf;
  const buf = checkAscii(s) ? null : Buffer.from(s, "utf8");
  if (s.length >= 16) {
    longStr = s;
    longBuf = buf;
  } else {
    shortStr = s;
    shortBuf = buf;
  }
  return buf;
}

export const byteLength = (s) => {
  const buf = getBuf(s);
  return buf === null ? s.length : buf.length;
};

export const byteAt = (i) => (s) => {
  const buf = getBuf(s);
  if (buf === null) {
    return i >= 0 && i < s.length ? s.charCodeAt(i) : -1;
  }
  return i >= 0 && i < buf.length ? buf[i] : -1;
};

export const byteSlice = (start) => (end) => (s) => {
  const buf = getBuf(s);
  if (buf === null) {
    const a = start < 0 ? 0 : start;
    const b = end > s.length ? s.length : end;
    return b <= a ? "" : s.slice(a, b);
  }
  const a = start < 0 ? 0 : start;
  const b = end > buf.length ? buf.length : end;
  return b <= a ? "" : buf.subarray(a, b).toString("utf8");
};

export const indexOfFrom = (needle) => (from) => (s) => {
  const buf = getBuf(s);
  if (buf === null) {
    if (from < 0 || from > s.length) return -1;
    return s.indexOf(needle, from);
  }
  if (from < 0 || from > buf.length) return -1;
  return buf.indexOf(needle, from, "utf8");
};

export const normalizeWs = (s) => {
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    if (c === 13 || c === 10 || c === 9 || c === 11 || c === 12) {
      return s.replace(/[\r\n\t\v\f]/g, " ");
    }
  }
  return s;
};

export const joinStrings = (parts) => parts.join("");

export const parseFloatRaw = (s) => Number.parseFloat(s);

export const formatPhpFloat = (n) => {
  if (Number.isNaN(n)) return "NAN";
  if (!Number.isFinite(n)) return n > 0 ? "INF" : "-INF";
  const abs = Math.abs(n);
  if (abs !== 0 && (abs < 1e-4 || abs >= 1e14)) {
    const s = n.toExponential().toUpperCase();
    const eIdx = s.indexOf("E");
    let mant = s.slice(0, eIdx);
    const expPart = s.slice(eIdx + 1);
    if (!mant.includes(".")) mant += ".0";
    const sign = expPart[0];
    const digits = expPart.slice(1).replace(/^0+/, "") || "0";
    return mant + "E" + sign + digits;
  }
  const s = String(n);
  return s.includes(".") ? s : s + ".0";
};

export const parseInt64 = (s) => Number.parseInt(s, 10) | 0;

export const isInt64String = (s) => {
  if (!/^-?\d+$/.test(s)) return false;
  try {
    const v = BigInt(s);
    return v >= -9223372036854775808n && v <= 9223372036854775807n;
  } catch {
    return false;
  }
};

export const byteToCharStr = (b) => String.fromCharCode(b & 0xff);
