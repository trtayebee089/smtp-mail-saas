/** How a domain's DNS gets its records: shared by the DNS page and the Add domain dialog. */
export const MODE_LABEL: Record<string, { label: string; tone: string }> = {
  api: { label: 'API', tone: 'ok' }, domain_connect: { label: 'Domain Connect', tone: 'info' }, manual: { label: 'Copy-paste', tone: 'neutral' },
};
