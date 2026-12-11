<script setup lang="ts">
const me = useMe();
const toast = useToast();
const email = ref('');
const password = ref('');
const busy = ref(false);
const card = ref<HTMLFormElement | null>(null);
let ctx: gsap.Context | undefined;

onMounted(() => {
  if (reducedMotion() || !card.value) return;
  ctx = gsap.context(() => {
    gsap.timeline()
      .fromTo(card.value, { autoAlpha: 0, y: 24, scale: 0.98 }, { autoAlpha: 1, y: 0, scale: 1, duration: 0.6 })
      .fromTo('[data-stagger]', { autoAlpha: 0, y: 10 }, { autoAlpha: 1, y: 0, stagger: 0.06, duration: 0.4 }, '-=0.3');
  }, card.value);
});
onBeforeUnmount(() => ctx?.revert());

async function submit() {
  busy.value = true;
  try {
    const r = await api<{ user: Me; csrfToken: string; mode?: Mode }>('/api/auth/login', { method: 'POST', body: { email: email.value, password: password.value } });
    setCsrf(r.csrfToken);
    gsap.to(card.value, { autoAlpha: 0, y: -10, duration: 0.25, onComplete: () => { me.value = { ...r.user, mode: r.mode }; navigateTo('/'); } });
  } catch (err) {
    toast('bad', (err as Error).message);
    if (!reducedMotion()) gsap.fromTo(card.value, { x: -8 }, { x: 0, duration: 0.5, ease: 'elastic.out(1, 0.3)' });
  } finally { busy.value = false; }
}
</script>

<template>
  <div class="login-wrap">
    <form ref="card" class="card login stack" @submit.prevent="submit">
      <div class="brand" data-stagger style="padding: 0">
        <div class="brand-mark"><Icon name="mail" :size="16" /></div>
        <div><div class="brand-name">MailInfra</div><div class="brand-sub">Internal email infrastructure</div></div>
      </div>
      <div class="field" data-stagger><label>Email</label><input v-model="email" class="input" type="email" autocomplete="username" required autofocus></div>
      <div class="field" data-stagger><label>Password</label><input v-model="password" class="input" type="password" autocomplete="current-password" required></div>
      <button class="btn primary" data-stagger :disabled="busy"><span v-if="busy" class="spinner" /><template v-else>Sign in</template></button>
      <div class="muted small" data-stagger>Authorized administrators only. All sensitive actions are audited.</div>
    </form>
  </div>
</template>
