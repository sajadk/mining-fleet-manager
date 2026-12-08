<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';

defineProps<{ avatarUrl: string | null }>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Profile picture', href: '/profile/avatar' },
];

const form = useForm<{ avatar: File | null }>({ avatar: null });

function onFileChange(event: Event) {
    form.avatar = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function upload() {
    form.post('/profile/avatar', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Head title="Profile picture" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex max-w-xl flex-col gap-6 p-4">
            <div class="flex items-center gap-4">
                <img
                    v-if="avatarUrl"
                    :src="avatarUrl"
                    alt="Your profile picture"
                    class="size-24 rounded-full border object-cover"
                />
                <div
                    v-else
                    class="flex size-24 items-center justify-center rounded-full border text-muted-foreground"
                >
                    None
                </div>
                <p class="text-sm text-muted-foreground">
                    JPG, PNG or WebP, up to 2 MB. Every upload is re-encoded to
                    a 256×256 JPEG on the server, so nothing but the picture is
                    kept.
                </p>
            </div>

            <form class="flex flex-col gap-3" @submit.prevent="upload">
                <Label for="avatar">Choose a picture</Label>
                <input
                    id="avatar"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    class="text-sm"
                    @change="onFileChange"
                />
                <p v-if="form.errors.avatar" class="text-sm text-red-600">
                    {{ form.errors.avatar }}
                </p>
                <div>
                    <Button
                        type="submit"
                        :disabled="!form.avatar || form.processing"
                        >Upload</Button
                    >
                </div>
            </form>
        </div>
    </AppLayout>
</template>
