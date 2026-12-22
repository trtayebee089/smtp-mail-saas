<script setup lang="ts">
/** Full-mode pages that are not ported to Nuxt yet (wave 2 of docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md). */
defineProps<{ name: string }>();
</script>

<template>
  <div class="page stack">
    <div class="card">
      <Empty :title="`${name} is not available here yet`" icon="info">
        This page is not part of this panel yet.
      </Empty>
    </div>
  </div>
</template>
