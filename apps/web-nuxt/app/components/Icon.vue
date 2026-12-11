<script setup lang="ts">
import type { IconName } from '~/utils/icons';
const props = withDefaults(defineProps<{ name: IconName; size?: number }>(), { size: 17 });
</script>

<template>
  <svg viewBox="0 0 24 24" :width="props.size" :height="props.size" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path :d="ICONS[props.name]" /></svg>
</template>
