// Number, date and label formatting. Dates read DD Mon YYYY, money is in pesos, time zone is Asia/Manila.

const nf = new Map();
function formatter(min, max) {
  const key = `${min}/${max}`;
  if (!nf.has(key)) nf.set(key, new Intl.NumberFormat('en-PH', { minimumFractionDigits: min, maximumFractionDigits: max }));
  return nf.get(key);
}

/** The text shown for one value of a measure. A missing value is an em dash, never 0. */
export function formatValue(value, measure) {
  if (value === null || value === undefined) return '\u2014';
  const d = measure.decimals ?? 0;
  switch (measure.format) {
    case 'currency': return (value < 0 ? '-' : '') + '\u20B1' + formatter(d, d).format(Math.abs(value));
    case 'percent': return formatter(d, d).format(value) + '%';
    case 'quantity': return formatter(0, d).format(value);
    default: return formatter(d, d).format(value);
  }
}

/** A change percentage with a sign and an arrow, so the direction is never carried by colour alone. */
export function formatDelta(value) {
  if (value === null || value === undefined) return '\u2014';
  if (value === 0) return '0.00%';
  return (value > 0 ? '\u25B2 +' : '\u25BC ') + formatter(2, 2).format(value) + '%';
}

const stamp = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Manila', day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true,
});

/** 13 Nov 2026, 02:05 PM from an ISO timestamp. */
export function formatAsOf(iso) {
  if (!iso) return 'not refreshed yet';
  const parts = Object.fromEntries(stamp.formatToParts(new Date(iso)).map((p) => [p.type, p.value]));
  return `${parts.day} ${parts.month} ${parts.year}, ${parts.hour}:${parts.minute} ${String(parts.dayPeriod).toUpperCase()}`;
}

/** Position of a value between the smallest and largest of a set, 0 to 1. */
export function heatLevel(value, min, max) {
  if (value === null || value === undefined || max === min) return 0;
  return Math.min(1, Math.max(0, (value - min) / (max - min)));
}

/** The label of a member for a person: its labels joined, with Total and All as words. */
export function memberText(member) {
  if (member.kind === 'all') return 'All';
  if (member.kind === 'total') return 'Total';
  return member.labels.filter((l) => l !== '').join(' / ');
}
