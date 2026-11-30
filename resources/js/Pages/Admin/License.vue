<script setup>
import { Head, useForm, router } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { useTrans } from '@/Composables/useTrans';
import { KeyIcon, CheckBadgeIcon } from '@heroicons/vue/24/outline';
import { uiLocale } from '@/lib/locale';

const { t } = useTrans();
const props = defineProps({ license: Object });

const form = useForm({ purchase_code: '' });
const submit = () => form.post(route('admin.license.store'), { preserveScroll: true, onSuccess: () => form.reset() });

function remove() {
    if (confirm(t('license.remove_confirm', 'Remove the licence from this site? You can then activate it on another site.'))) {
        router.delete(route('admin.license.destroy'), { preserveScroll: true });
    }
}

const date = (iso) => (iso ? new Date(iso).toLocaleDateString(uiLocale(), { year: 'numeric', month: 'long', day: 'numeric' }) : '');
</script>

<template>
    <Head :title="t('license.title', 'License')" />

    <AdminLayout>
        <div class="mx-auto max-w-2xl space-y-6 p-4 sm:p-6">
            <h2 class="text-lg font-semibold text-gray-800 dark:text-gray-100">{{ t('license.title', 'License') }}</h2>

            <section v-if="license.activated" class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm dark:border-emerald-800 dark:bg-gray-800">
                <div class="flex items-center gap-3">
                    <CheckBadgeIcon class="h-8 w-8 text-emerald-600" />
                    <div>
                        <p class="font-semibold text-gray-800 dark:text-gray-100">{{ t('license.active', 'Your licence is active on this site.') }}</p>
                        <p class="text-sm text-gray-500 dark:text-gray-400" dir="ltr">{{ license.domain }}</p>
                    </div>
                </div>
                <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ t('license.code', 'Purchase code') }}</dt><dd class="font-mono text-gray-800 dark:text-gray-100" dir="ltr">{{ license.code }}</dd></div>
                    <div v-if="license.buyer"><dt class="text-gray-500 dark:text-gray-400">{{ t('license.buyer', 'Buyer') }}</dt><dd class="text-gray-800 dark:text-gray-100">{{ license.buyer }}</dd></div>
                    <div v-if="license.type"><dt class="text-gray-500 dark:text-gray-400">{{ t('license.type', 'Licence type') }}</dt><dd class="text-gray-800 dark:text-gray-100">{{ license.type }}</dd></div>
                    <div v-if="license.supported_until"><dt class="text-gray-500 dark:text-gray-400">{{ t('license.support', 'Support until') }}</dt><dd class="text-gray-800 dark:text-gray-100">{{ date(license.supported_until) }}</dd></div>
                </dl>
                <InputError class="mt-3" :message="form.errors.purchase_code" />
                <button type="button" class="mt-5 text-sm text-red-600 hover:underline dark:text-red-400" @click="remove">{{ t('license.remove', 'Remove the licence from this site') }}</button>
            </section>

            <form v-else class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800" @submit.prevent="submit">
                <div class="flex items-center gap-3">
                    <KeyIcon class="h-7 w-7 text-[var(--accent-600)]" />
                    <p class="font-semibold text-gray-800 dark:text-gray-100">{{ t('license.enter', 'Enter your Envato purchase code') }}</p>
                </div>
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                    {{ t('license.hint', 'You find it in your Envato account under Downloads, then “License certificate & purchase code”. One code activates one live site; local and test addresses are always free.') }}
                </p>
                <input
                    v-model="form.purchase_code"
                    dir="ltr"
                    autocomplete="off"
                    required
                    placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
                    class="mt-4 block w-full rounded-xl border-gray-300 font-mono text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                />
                <InputError class="mt-2" :message="form.errors.purchase_code" />
                <p v-if="license.domain && license.domain !== license.current_domain" class="mt-2 text-xs text-amber-700 dark:text-amber-300">
                    {{ t('license.moved', 'The saved licence belongs to :domain. Activate it again for this address.', { domain: license.domain }) }}
                </p>
                <button type="submit" :disabled="form.processing" class="mt-4 rounded-xl bg-[var(--accent-600)] px-5 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50">
                    {{ form.processing ? t('license.checking', 'Checking…') : t('license.activate', 'Activate') }}
                </button>
            </form>
        </div>
    </AdminLayout>
</template>
