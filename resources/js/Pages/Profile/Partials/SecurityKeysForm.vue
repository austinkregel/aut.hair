<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import JetActionSection from '@/Components/ActionSection.vue';
import JetButton from '@/Components/Button.vue';
import JetConfirmsPassword from '@/Components/ConfirmsPassword.vue';
import JetDangerButton from '@/Components/DangerButton.vue';
import JetInput from '@/Components/Input.vue';
import JetInputError from '@/Components/InputError.vue';
import JetLabel from '@/Components/Label.vue';

defineProps({
    securityKeys: Array,
});

const name = ref('');
const waiting = ref(false);
const error = ref('');

const prettyDate = (value) => new Date(value).toLocaleString();

const messageFor = (e) => {
    if (e.name === 'InvalidStateError') {
        return 'This key is already registered to your account.';
    }
    if (e.name === 'NotAllowedError') {
        return 'The key was not touched in time, or the request was cancelled.';
    }
    const errors = e.response?.data?.errors;

    return errors ? Object.values(errors)[0][0] : (e.response?.data?.message ?? e.message);
};

const addKey = async () => {
    waiting.value = true;
    error.value = '';

    try {
        if (! window.PublicKeyCredential?.parseCreationOptionsFromJSON) {
            throw new Error('This browser cannot register security keys. Update it, or use another one.');
        }

        const { data } = await axios.get(route('passkey.registration-options'));
        const credential = await navigator.credentials.create({
            publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(data.options),
        });

        await axios.post(route('passkey.store'), { name: name.value, credential: credential.toJSON() });

        name.value = '';
        router.reload({ only: ['securityKeys'] });
    } catch (e) {
        error.value = messageFor(e);
    } finally {
        waiting.value = false;
    }
};

const removeKey = async (key) => {
    error.value = '';

    try {
        await axios.delete(route('passkey.destroy', key.id));
        router.reload({ only: ['securityKeys'] });
    } catch (e) {
        error.value = messageFor(e);
    }
};
</script>

<template>
    <JetActionSection>
        <template #title>
            Security Keys
        </template>

        <template #description>
            Sign in by touching a hardware key, such as a YubiKey.
        </template>

        <template #content>
            <div class="max-w-xl text-sm text-slate-600 dark:text-slate-300">
                A registered key signs in to your account with only your email and a touch. It does not ask for your password, a PIN or a two factor code, so anyone holding the key can sign in as you. Remove a key here as soon as you lose it.
            </div>

            <ul v-if="securityKeys.length > 0" class="mt-5 max-w-xl divide-y divide-slate-200 dark:divide-slate-700">
                <li v-for="key in securityKeys" :key="key.id" class="flex items-center justify-between gap-4 py-3">
                    <div class="min-w-0">
                        <div class="truncate text-sm font-medium text-slate-900 dark:text-slate-100">
                            {{ key.name }}
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">
                            Added {{ prettyDate(key.created_at) }},
                            {{ key.last_used_at ? `last used ${prettyDate(key.last_used_at)}` : 'never used' }}
                        </div>
                    </div>

                    <JetConfirmsPassword title="Remove Security Key" button="Remove" @confirmed="removeKey(key)">
                        <JetDangerButton type="button" :aria-label="`Remove ${key.name}`">
                            Remove
                        </JetDangerButton>
                    </JetConfirmsPassword>
                </li>
            </ul>

            <div class="mt-5 max-w-xl">
                <JetLabel for="security_key_name" value="Name for a new key" />
                <JetInput
                    id="security_key_name"
                    v-model="name"
                    type="text"
                    class="mt-1 block w-3/4"
                    placeholder="Blue YubiKey"
                    maxlength="255"
                />
                <JetInputError :message="error" class="mt-2" />

                <div class="mt-4 flex items-center gap-3">
                    <JetConfirmsPassword @confirmed="addKey">
                        <JetButton type="button" :class="{ 'opacity-25': waiting || ! name.trim() }" :disabled="waiting || ! name.trim()">
                            Add Key
                        </JetButton>
                    </JetConfirmsPassword>

                    <span v-if="waiting" role="status" class="text-sm text-slate-600 dark:text-slate-300">
                        Plug in your key and touch it.
                    </span>
                </div>
            </div>
        </template>
    </JetActionSection>
</template>
