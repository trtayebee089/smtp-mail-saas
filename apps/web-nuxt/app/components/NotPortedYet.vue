<script setup lang="ts">
/** Full-mode pages that are not ported to Nuxt yet (wave 2 of docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md). */
defineProps<{ name: string }>();
</script>

<template>
  <div class="page stack">
    <div class="card">
      <Empty :title="`${name} is not in the Nuxt panel yet`" icon="info">
        This full-mode page is still served by the React panel (<span class="mono">apps/web</span>). It will be ported in wave 2, after the pilot.
      </Empty>
    </div>
  </div>
</template>
