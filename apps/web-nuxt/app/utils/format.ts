export const fmtDate = (d: string | null | undefined) => (d ? new Date(d).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '—');

export const fmtAgo = (d: string | null | undefined) => {
  if (!d) return 'never';
  const s = (Date.now() - new Date(d).getTime()) / 1000;
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)}m ago`;
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
  return `${Math.floor(s / 86400)}d ago`;
};

/** Toggle an id in a Set, returning a new Set (keeps reactivity simple). */
export function toggleIn(set: Set<string>, id: string) {
  const n = new Set(set);
  if (n.has(id)) n.delete(id); else n.add(id);
  return n;
}
