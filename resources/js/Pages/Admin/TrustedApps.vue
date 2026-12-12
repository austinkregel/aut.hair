<script setup>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

defineProps({
    apps: { type: Array, default: () => [] },
});

const setTrusted = (app, trusted) => {
    router.put(route('admin.trusted-apps.update', app.id), { first_party: trusted }, { preserveScroll: true });
};
</script>

<template>
    <AppLayout title="Trusted Apps">
        <template #header>
            <h2 class="font-semibold text-xl text-slate-800 dark:text-slate-100 leading-tight">
                Trusted Apps
            </h2>
        </template>

        <div class="py-8">
            <div class="max-w-7xl w-full px-4 sm:px-6 mx-auto lg:px-8">
                <div class="bg-white dark:bg-slate-900 overflow-hidden shadow sm:rounded-lg">
                    <div class="px-4 py-5 sm:px-6 border-b border-slate-200 dark:border-slate-700">
                        <h3 class="text-lg font-medium leading-6 text-slate-800 dark:text-slate-100">
                            Apps that sign in through aut.hair
                        </h3>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-300">
                            A trusted app skips the "Authorize your account" screen. People still need a team with access to it. Changing an app's redirect address removes its trust.
                        </p>
                    </div>

                    <p v-if="!apps.length" class="px-4 py-6 sm:px-6 text-sm text-slate-500 dark:text-slate-400">
                        No apps yet.
                    </p>

                    <ul v-else role="list" class="divide-y divide-slate-200 dark:divide-slate-700">
                        <li v-for="app in apps" :key="app.id" class="px-4 py-4 sm:px-6 flex flex-wrap items-center justify-between gap-3">
                            <div class="text-sm min-w-0">
                                <p class="font-medium text-slate-900 dark:text-slate-100">
                                    {{ app.name }}
                                    <span v-if="app.first_party" class="ml-1 inline-flex items-center rounded-full bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300 px-2 py-0.5 text-xs font-semibold">Trusted</span>
                                </p>
                                <p class="mt-0.5 font-mono text-slate-500 dark:text-slate-400 break-all">{{ app.redirect }}</p>
                                <p class="mt-0.5 text-slate-500 dark:text-slate-400">{{ app.team ? `Team: ${app.team}` : 'No team' }}</p>
                            </div>
                            <SecondaryButton v-if="app.first_party" type="button" :aria-label="`Stop trusting ${app.name}`" @click="setTrusted(app, false)">Stop trusting</SecondaryButton>
                            <PrimaryButton v-else type="button" :aria-label="`Trust ${app.name}`" @click="setTrusted(app, true)">Trust</PrimaryButton>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
