<script setup lang="ts">
const me = useMe();
onMounted(() => {
  setUnauthorizedHandler(() => { me.value = null; setCsrf(null); });
  api<{ user: Me; csrfToken: string | null; mode?: Mode }>('/api/auth/me')
    .then((r) => { setCsrf(r.csrfToken); me.value = { ...r.user, mode: r.mode }; })
    .catch(() => { me.value = null; });
});
</script>

<template>
  <div v-if="me === undefined" class="login-wrap"><div class="spinner" /></div>
  <LoginForm v-else-if="!me" />
  <NuxtLayout v-else><NuxtPage /></NuxtLayout>
  <ToastZone />
</template>
