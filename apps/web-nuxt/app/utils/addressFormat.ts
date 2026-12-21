/** Address formats for new mailboxes: how a first and last name become the part before the @. */
export const ADDRESS_FORMATS = [
  { value: 'first.last', example: 'anna.lee' },
  { value: 'flast', example: 'alee' },
  { value: 'firstlast', example: 'annalee' },
  { value: 'f.last', example: 'a.lee' },
  { value: 'firstl', example: 'annal' },
  { value: 'first', example: 'anna' },
] as const;
export type AddressFormat = (typeof ADDRESS_FORMATS)[number]['value'];

/** Same rule the API enforces: a-z, 0-9, ". _ + -", starting and ending with a letter or digit. */
export const LOCAL_PART_RE = /^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?$/;

const clean = (s: string) => s.toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]/g, '');

/** Builds the address from the name. With only one of the two names, that name is used on its own. */
export function formatLocalPart(first: string, last: string, format: string): string {
  const f = clean(first), l = clean(last);
  if (!f || !l) return f || l;
  switch (format) {
    case 'flast': return `${f[0]}${l}`;
    case 'firstlast': return `${f}${l}`;
    case 'f.last': return `${f[0]}.${l}`;
    case 'firstl': return `${f}${l[0]}`;
    case 'first': return f;
    default: return `${f}.${l}`;
  }
}

/** One mailbox row on the Create mailboxes form. `custom` is null until the user types their own address. */
export type MailboxRow = { id: number; first: string; last: string; custom: string | null };

/** What the user typed as their own address, tidied: lower case, no spaces, anything from "@" on dropped. */
export const tidyCustomAddress = (v: string) => v.split('@')[0]!.trim().toLowerCase().replace(/\s+/g, '');

/** Turns pasted lines into rows: "Anna Lee" fills the name fields, a single word or an email becomes the address. */
export function rowsFromText(text: string, nextId: () => number): MailboxRow[] {
  return text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean).map((line) => {
    if (line.includes('@')) return { id: nextId(), first: '', last: '', custom: tidyCustomAddress(line) };
    const parts = line.split(/[\s,;\t]+/).filter(Boolean);
    if (parts.length === 1) return { id: nextId(), first: '', last: '', custom: parts[0]!.toLowerCase() };
    return { id: nextId(), first: parts[0]!, last: parts.slice(1).join(' '), custom: null };
  });
}
