<script setup lang="ts">
import type { IconName } from '~/utils/icons';
withDefaults(defineProps<{ title: string; icon?: IconName }>(), { icon: 'info' });
</script>

<template>
  <div class="empty"><Icon :name="icon" :size="28" /><h4>{{ title }}</h4><div><slot /></div></div>
</template>
