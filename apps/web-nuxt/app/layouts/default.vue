<script setup lang="ts">
const { me, mailboxMode, can } = useAuth();
const meState = useMe();
const route = useRoute();
const navRef = ref<HTMLElement | null>(null);
const indRef = ref<HTMLDivElement | null>(null);
const nav = computed(() => (mailboxMode.value ? NAV_MAILBOXES : NAV).filter((n) => !('min' in n) || !n.min || can(n.min)));
/** Pages above the user's role (for example the platform's mail servers) redirect home. */
const restricted = (path: string) => [...NAV, ...NAV_MAILBOXES].find((n): n is NavLinkItem => 'to' in n && n.to !== '/' && path.startsWith(n.to) && !!n.min);
const isActive = (to: string) => (to === '/' ? route.path === '/' : route.path.startsWith(to));
const current = computed(() => nav.value.find((n): n is NavLinkItem => 'to' in n && isActive(n.to)));
const menuOpen = ref(false); // small screens: the sidebar is a drawer
watch(() => route.path, () => { menuOpen.value = false; });
const theme = ref(typeof document !== 'undefined' ? document.documentElement.dataset.theme ?? 'dark' : 'dark');

// Mailbox mode has no sending, pilot, go-live, suppression or reputation pages.
watchEffect(() => { if (mailboxMode.value && FULL_ONLY_ROUTES.includes(route.path)) navigateTo('/', { replace: true }); });
watchEffect(() => { const r = restricted(route.path); if (meState.value && r?.min && !can(r.min)) navigateTo('/', { replace: true }); });

// Sliding active indicator in the sidebar.
watchMounted(() => route.path, () => {
  const active = navRef.value?.querySelector<HTMLElement>('a.active');
  if (!active || !indRef.value) return;
  const y = active.offsetTop;
  if (reducedMotion()) gsap.set(indRef.value, { y, opacity: 1 });
  else gsap.to(indRef.value, { y, opacity: 1, duration: 0.45, ease: 'expo.out' });
});

// Sidebar entrance on first load.
let ctx: gsap.Context | undefined;
onMounted(() => {
  if (reducedMotion()) return;
  ctx = gsap.context(() => {
    gsap.fromTo('.nav a, .brand', { autoAlpha: 0, x: -12 }, { autoAlpha: 1, x: 0, stagger: 0.035, duration: 0.5, delay: 0.05, clearProps: 'all' });
  });
});
onBeforeUnmount(() => ctx?.revert());

function toggleTheme() {
  const next = theme.value === 'light' ? 'dark' : 'light';
  theme.value = next;
  document.documentElement.dataset.theme = next;
  try { localStorage.setItem('mi-theme', next); } catch { /* storage unavailable */ }
}

async function logout() {
  await api('/api/auth/logout', { method: 'POST' }).catch(() => undefined);
  setCsrf(null);
  meState.value = null;
}
</script>

<template>
  <div class="shell">
    <div v-if="menuOpen" class="sidebar-backdrop" @click="menuOpen = false" />
    <aside :class="['sidebar', { open: menuOpen }]">
      <div class="brand">
        <BrandMark :size="32" />
        <div><div class="brand-name">MailVolt</div><div class="brand-sub">{{ mailboxMode ? 'Mailboxes for your domains' : 'Email infrastructure' }}</div></div>
        <button class="btn sm ghost menu-close" aria-label="Close menu" @click="menuOpen = false"><Icon name="x" /></button>
      </div>
      <nav ref="navRef" class="nav">
        <div ref="indRef" class="nav-indicator" />
        <template v-for="(n, i) in nav" :key="'to' in n ? n.to : `s${i}`">
          <div v-if="'section' in n" class="nav-section">{{ n.section }}</div>
          <NuxtLink v-else :to="n.to" :class="{ active: isActive(n.to) }" active-class="" exact-active-class=""><Icon :name="n.icon" />{{ n.label }}</NuxtLink>
        </template>
      </nav>
      <div class="sidebar-foot">
        <div class="small"><div style="font-weight: 600">{{ me.name }}</div><div class="muted">{{ me.email }} · {{ me.role }}</div></div>
        <div class="row">
          <button class="btn sm ghost" title="Toggle theme" @click="toggleTheme"><Icon name="sun" />{{ theme === 'light' ? 'Dark' : 'Light' }}</button>
          <button class="btn sm ghost" @click="logout"><Icon name="logout" />Sign out</button>
        </div>
      </div>
    </aside>
    <main class="main">
      <header class="topbar">
        <button class="btn sm ghost menu-btn" aria-label="Open menu" :aria-expanded="menuOpen" @click="menuOpen = true"><Icon name="menu" :size="20" /></button>
        <div><h1>{{ current?.title ?? 'MailVolt' }}</h1><div class="crumb">{{ current?.crumb }}</div></div>
      </header>
      <div class="content"><slot /></div>
    </main>
  </div>
</template>
