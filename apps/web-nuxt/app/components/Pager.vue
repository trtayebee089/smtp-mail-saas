<script setup lang="ts">
const props = defineProps<{ page: number; pageSize: number; total: number }>();
const emit = defineEmits<{ page: [p: number] }>();
const pages = computed(() => Math.max(1, Math.ceil(props.total / props.pageSize)));
const from = computed(() => (props.total ? (props.page - 1) * props.pageSize + 1 : 0));
</script>

<template>
  <div class="pager">
    <span>{{ from.toLocaleString() }}–{{ Math.min(total, page * pageSize).toLocaleString() }} of {{ total.toLocaleString() }}</span>
    <span class="spacer" />
    <button class="btn sm" :disabled="page <= 1" @click="emit('page', page - 1)">Previous</button>
    <span>Page {{ page }} / {{ pages }}</span>
    <button class="btn sm" :disabled="page >= pages" @click="emit('page', page + 1)">Next</button>
  </div>
</template>
