export type Mode = 'full' | 'mailboxes';
export type Role = 'owner' | 'admin' | 'operator' | 'viewer';
export type Me = { id: string; email: string; name: string; role: Role; mode?: Mode };

const RANK: Record<Role, number> = { viewer: 0, operator: 1, admin: 2, owner: 3 };

/** Signed-in user: undefined while loading, null when signed out. */
export const useMe = () => useState<Me | null | undefined>('me', () => undefined);

/** Role checks and mode for pages (only rendered once signed in). */
export function useAuth() {
  const state = useMe();
  const me = computed(() => state.value as Me);
  const can = (role: Role) => !!state.value && RANK[state.value.role] >= RANK[role];
  /** Phase-1 Mailbox mode hides sending, warm-up, pilot, reputation and suppressions (see docs/PHASE1_SIMPLE_PLAN.md). */
  const mailboxMode = computed(() => state.value?.mode === 'mailboxes');
  return { me, can, mailboxMode };
}
