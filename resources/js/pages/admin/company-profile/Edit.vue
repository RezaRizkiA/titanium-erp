<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Building2, Lock, Trash2, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

interface CompanyProfileData {
    id: number;
    name: string;
    tax_id: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    currency_code: string;
    logo_url: string | null;
}

const props = defineProps<{
    profile: CompanyProfileData;
    canUpdate: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Company Profile',
        href: '/admin/company-profile',
    },
];

const page = usePage<SharedData>();

const isDemoMode = computed(() => Boolean(page.props.demo?.enabled));
const canEdit = computed(() => props.canUpdate && !isDemoMode.value);

const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);

const form = useForm<{
    name: string;
    tax_id: string;
    email: string;
    phone: string;
    address: string;
    logo: File | null;
}>({
    name: props.profile.name,
    tax_id: props.profile.tax_id ?? '',
    email: props.profile.email ?? '',
    phone: props.profile.phone ?? '',
    address: props.profile.address ?? '',
    logo: null,
});

const fileInputRef = ref<HTMLInputElement | null>(null);
const localPreviewUrl = ref<string | null>(null);
const isRemovingLogo = ref(false);

const previewLogoUrl = computed(() => localPreviewUrl.value ?? props.profile.logo_url);

const revokeLocalPreview = (): void => {
    if (localPreviewUrl.value) {
        URL.revokeObjectURL(localPreviewUrl.value);
        localPreviewUrl.value = null;
    }
};

const clearFileSelection = (): void => {
    revokeLocalPreview();
    form.logo = null;

    if (fileInputRef.value) {
        fileInputRef.value.value = '';
    }
};

const syncFormFromProfile = (profile: CompanyProfileData): void => {
    form.name = profile.name;
    form.tax_id = profile.tax_id ?? '';
    form.email = profile.email ?? '';
    form.phone = profile.phone ?? '';
    form.address = profile.address ?? '';
};

watch(
    () => props.profile,
    (nextProfile) => {
        syncFormFromProfile(nextProfile);
    },
);

const handleLogoChange = (event: Event): void => {
    const target = event.target as HTMLInputElement;
    const file = target.files?.[0] ?? null;

    revokeLocalPreview();
    form.logo = file;
    form.clearErrors('logo');

    if (file) {
        localPreviewUrl.value = URL.createObjectURL(file);
    }
};

const submit = (): void => {
    if (!canEdit.value) {
        return;
    }

    form.post(route('admin.company-profile.update'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            clearFileSelection();
        },
    });
};

const removeLogo = (): void => {
    if (!canEdit.value || !props.profile.logo_url) {
        return;
    }

    isRemovingLogo.value = true;
    router.delete(route('admin.company-profile.destroy-logo'), {
        preserveScroll: true,
        onSuccess: () => {
            clearFileSelection();
        },
        onFinish: () => {
            isRemovingLogo.value = false;
        },
    });
};

onBeforeUnmount(() => {
    revokeLocalPreview();
});
</script>

<template>
    <Head title="Company Profile" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Company Profile</h1>
                <p class="text-sm text-muted-foreground">Manage your organization identity, official contact details, and sidebar branding.</p>
            </div>

            <div
                v-if="flashSuccess"
                class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-200"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="flashError"
                class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ flashError }}
            </div>

            <div
                v-if="isDemoMode"
                class="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <Lock class="h-4 w-4 shrink-0" />
                <span>Company profile and logo are locked to read-only in Demo Mode.</span>
            </div>

            <div
                v-else-if="!canUpdate"
                class="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <Lock class="h-4 w-4 shrink-0" />
                <span>You have read-only access to the company profile. Contact a Super Admin to make changes.</span>
            </div>

            <form class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle>Company Information</CardTitle>
                        <CardDescription>Displayed on the application sidebar and official ERP records.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-5">
                        <div class="grid gap-2">
                            <Label for="company-name">Company Name</Label>
                            <Input
                                id="company-name"
                                v-model="form.name"
                                :disabled="!canEdit || form.processing"
                                required
                                maxlength="150"
                                placeholder="PT Titanium Jaya Distribusi"
                            />
                            <InputError :message="form.errors.name" />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="company-tax-id">Tax ID (NPWP)</Label>
                                <Input
                                    id="company-tax-id"
                                    v-model="form.tax_id"
                                    :disabled="!canEdit || form.processing"
                                    maxlength="50"
                                    placeholder="01.234.567.8-901.000"
                                />
                                <InputError :message="form.errors.tax_id" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="company-currency">Base Currency</Label>
                                <Input id="company-currency" :model-value="profile.currency_code" disabled class="bg-muted font-medium" />
                                <p class="text-xs text-muted-foreground">Locked to IDR for the MVP single-company configuration.</p>
                            </div>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="company-email">Official Email</Label>
                                <Input
                                    id="company-email"
                                    v-model="form.email"
                                    type="email"
                                    :disabled="!canEdit || form.processing"
                                    maxlength="150"
                                    placeholder="info@titanium-erp.test"
                                />
                                <InputError :message="form.errors.email" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="company-phone">Official Phone</Label>
                                <Input
                                    id="company-phone"
                                    v-model="form.phone"
                                    :disabled="!canEdit || form.processing"
                                    maxlength="30"
                                    placeholder="021-5550199"
                                />
                                <InputError :message="form.errors.phone" />
                            </div>
                        </div>

                        <div class="grid gap-2">
                            <Label for="company-address">Head Office Address</Label>
                            <textarea
                                id="company-address"
                                v-model="form.address"
                                :disabled="!canEdit || form.processing"
                                rows="4"
                                maxlength="1000"
                                placeholder="Full street address, industrial estate, city, postal code"
                                class="flex min-h-[96px] w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                            />
                            <InputError :message="form.errors.address" />
                        </div>

                        <div v-if="canEdit" class="flex items-center justify-end gap-3 pt-2">
                            <Button type="submit" :disabled="form.processing || isRemovingLogo">
                                {{ form.processing ? 'Saving...' : 'Save Changes' }}
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <Card class="h-fit">
                    <CardHeader>
                        <CardTitle>Company Logo</CardTitle>
                        <CardDescription>Shown in the top-left corner of the sidebar.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <div class="flex flex-col items-center justify-center rounded-lg border border-dashed bg-muted/30 p-6">
                            <div
                                v-if="previewLogoUrl"
                                class="flex h-28 w-28 items-center justify-center overflow-hidden rounded-lg border bg-background p-2"
                            >
                                <img :src="previewLogoUrl" :alt="profile.name" class="h-full w-full object-contain" />
                            </div>
                            <div v-else class="flex h-28 w-28 items-center justify-center rounded-lg border bg-background text-muted-foreground">
                                <Building2 class="h-10 w-10" />
                            </div>

                            <p v-if="localPreviewUrl" class="mt-3 text-xs font-medium text-primary">Preview of selected logo (not saved yet)</p>
                            <p v-else-if="!profile.logo_url" class="mt-3 text-xs text-muted-foreground">No custom logo uploaded</p>
                        </div>

                        <div v-if="canEdit" class="space-y-3">
                            <HeadingSmall title="Upload New Logo" description="Accepted formats: JPG, JPEG, PNG, WEBP (max 2 MB)." />

                            <div class="grid gap-2">
                                <Label for="company-logo" class="sr-only">Company Logo File</Label>
                                <input
                                    id="company-logo"
                                    ref="fileInputRef"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.webp"
                                    :disabled="form.processing || isRemovingLogo"
                                    class="block w-full cursor-pointer rounded-md border border-input bg-background text-sm text-muted-foreground file:mr-3 file:cursor-pointer file:border-0 file:border-r file:border-input file:bg-muted file:px-3 file:py-2 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/80 disabled:cursor-not-allowed disabled:opacity-50"
                                    @change="handleLogoChange"
                                />
                                <InputError :message="form.errors.logo" />
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <Button v-if="localPreviewUrl" type="button" variant="outline" size="sm" @click="clearFileSelection">
                                    <X class="mr-1.5 h-3.5 w-3.5" />
                                    Cancel Selection
                                </Button>

                                <Button
                                    v-if="profile.logo_url"
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    :disabled="form.processing || isRemovingLogo"
                                    @click="removeLogo"
                                >
                                    <Trash2 class="mr-1.5 h-3.5 w-3.5" />
                                    {{ isRemovingLogo ? 'Removing...' : 'Remove Logo' }}
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </form>
        </div>
    </AppLayout>
</template>
