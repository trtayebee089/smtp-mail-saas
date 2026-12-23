/** Quick check of a forwarding address before it is sent; the server checks again. Returns a message, or null when fine. */
export function forwardingProblem(address: string, ownEmail?: string | null): string | null {
  if (!address) return null;
  if (address.length > 254) return 'This address is too long.';
  if (!/^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(address)) return 'Enter one valid email address.';
  if (ownEmail && address === ownEmail.toLowerCase()) return 'A mailbox cannot forward to itself.';
  return null;
}
