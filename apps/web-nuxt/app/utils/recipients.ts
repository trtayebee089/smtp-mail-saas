export type Rcpt = { email: string; name?: string; vars?: Record<string, string> };

/** Accepts "email" per line, "Name <email>", or a CSV with a header row (email, name, any other column → {{variable}}). */
export function parseRecipients(text: string): Rcpt[] {
  const lines = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
  if (!lines.length) return [];
  const split = (l: string) => (l.match(/("([^"]|"")*"|[^,]*)(,|$)/g) ?? []).map((c) => c.replace(/,$/, '').replace(/^"|"$/g, '').replace(/""/g, '"').trim()).slice(0, -1);
  const header = split(lines[0]!).map((h) => h.toLowerCase().replace(/\s+/g, '_'));
  if (header.includes('email')) {
    return lines.slice(1).map((l) => {
      const cols = split(l);
      const rec: Record<string, string> = Object.fromEntries(header.map((h, i) => [h, cols[i] ?? '']));
      const { email, name, ...vars } = rec;
      return { email: email ?? '', name: name || undefined, vars };
    });
  }
  return lines.map((l) => {
    const m = /^(.*)<([^>]+)>$/.exec(l);
    if (m) return { email: m[2]!.trim(), name: m[1]!.replace(/"/g, '').trim() || undefined };
    const [email, name] = l.split(/[,;\t]/).map((s) => s.trim());
    return { email: email ?? '', name: name || undefined };
  });
}
