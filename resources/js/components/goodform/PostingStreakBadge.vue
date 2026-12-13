<script setup lang="ts">
defineProps<{
    currentStreakDays: number;
    longestStreakDays: number;
    postsLast7Days: number;
}>();
</script>

<template>
    <div class="inline-flex items-center gap-3 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-200">
        <span class="font-semibold">{{ currentStreakDays }}d streak</span>
        <span class="opacity-60">•</span>
        <span>Best {{ longestStreakDays }}d</span>
        <span class="opacity-60">•</span>
        <span>{{ postsLast7Days }} posts / 7d</span>
    </div>
</template>
