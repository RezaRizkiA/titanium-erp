<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthBase from '@/layouts/AuthLayout.vue';
import type { DemoAccountOption } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';

withDefaults(
    defineProps<{
        status?: string;
        canResetPassword: boolean;
        demoAccounts?: DemoAccountOption[];
    }>(),
    {
        demoAccounts: () => [],
    },
);

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const fillDemoAccount = (account: DemoAccountOption) => {
    form.email = account.email;
    form.password = account.password;
    form.clearErrors();
};

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <AuthBase title="Log in to your account" description="Enter your email and password below to log in">
        <Head title="Log in" />

        <div v-if="status" class="mb-4 text-center text-sm font-medium text-green-600">
            {{ status }}
        </div>

        <form @submit.prevent="submit" class="flex flex-col gap-6">
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label for="email">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        required
                        autofocus
                        tabindex="1"
                        autocomplete="email"
                        v-model="form.email"
                        placeholder="email@example.com"
                    />
                    <InputError :message="form.errors.email" />
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <Label for="password">Password</Label>
                        <TextLink v-if="canResetPassword" :href="route('password.request')" class="text-sm" :tabindex="5">
                            Forgot password?
                        </TextLink>
                    </div>
                    <Input
                        id="password"
                        type="password"
                        required
                        tabindex="2"
                        autocomplete="current-password"
                        v-model="form.password"
                        placeholder="Password"
                    />
                    <InputError :message="form.errors.password" />
                </div>

                <div class="flex items-center justify-between" tabindex="3">
                    <Label for="remember" class="flex items-center space-x-3">
                        <Checkbox id="remember" v-model:checked="form.remember" tabindex="4" />
                        <span>Remember me</span>
                    </Label>
                </div>

                <Button type="submit" class="mt-4 w-full" tabindex="4" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    Log in
                </Button>
            </div>
        </form>

        <div v-if="demoAccounts.length > 0" class="rounded-lg border border-border bg-card p-3.5 shadow-sm">
            <div class="mb-2.5 flex items-center justify-between gap-2">
                <h2 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Quick-Fill Demo Accounts</h2>
            </div>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <button
                    v-for="account in demoAccounts"
                    :key="account.email"
                    type="button"
                    @click="fillDemoAccount(account)"
                    class="flex min-w-0 flex-col gap-1 rounded-md border border-border bg-background p-2.5 text-left transition-colors hover:border-sky-300 hover:bg-sky-50/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring dark:hover:border-sky-800 dark:hover:bg-sky-950/30"
                >
                    <span class="truncate text-xs font-medium text-foreground" :title="account.label">{{ account.label }}</span>
                    <span class="truncate text-[11px] font-medium text-sky-700 dark:text-sky-300" :title="account.role">{{ account.role }}</span>
                    <span class="truncate font-mono text-[11px] text-muted-foreground" :title="account.email">{{ account.email }}</span>
                    <span
                        v-if="account.note"
                        class="mt-0.5 inline-block max-w-full truncate rounded bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground"
                        :title="account.note"
                    >
                        {{ account.note }}
                    </span>
                </button>
            </div>
        </div>
    </AuthBase>
</template>
