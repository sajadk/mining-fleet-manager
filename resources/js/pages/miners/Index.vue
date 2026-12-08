<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

interface PoolChange {
    id: number;
    old_pool_url: string;
    new_pool_url: string;
    ip_address: string;
    changed_at: string;
}

interface Miner {
    id: number;
    name: string;
    ip_address: string;
    pool_url: string;
    worker_name: string;
    pool_changes: PoolChange[];
}

defineProps<{ miners: Miner[] }>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Miners', href: '/miners' }];

const createForm = useForm({
    name: '',
    ip_address: '',
    pool_url: 'stratum+tcp://',
    worker_name: '',
});

const poolUrlPlaceholder = 'stratum+ssl://pool.example.com:443';

function createMiner() {
    createForm.post('/miners', {
        preserveScroll: true,
        onSuccess: () => createForm.reset(),
    });
}

// One pool form per miner being edited
const editingId = ref<number | null>(null);
const poolForm = useForm({ pool_url: '' });

function startEdit(miner: Miner) {
    editingId.value = miner.id;
    poolForm.clearErrors();
    poolForm.pool_url = miner.pool_url;
}

function savePool(miner: Miner) {
    poolForm.patch(`/miners/${miner.id}/pool`, {
        preserveScroll: true,
        onSuccess: () => (editingId.value = null),
    });
}
</script>

<template>
    <Head title="Miners" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4">
            <section class="rounded-xl border p-4">
                <h2 class="mb-4 text-lg font-semibold">Add a miner</h2>
                <form
                    class="grid gap-4 md:grid-cols-2"
                    @submit.prevent="createMiner"
                >
                    <div class="grid gap-1">
                        <Label for="name">Name</Label>
                        <Input
                            id="name"
                            v-model="createForm.name"
                            required
                            maxlength="100"
                        />
                        <p
                            v-if="createForm.errors.name"
                            class="text-sm text-red-600"
                        >
                            {{ createForm.errors.name }}
                        </p>
                    </div>
                    <div class="grid gap-1">
                        <Label for="ip_address">IP address</Label>
                        <Input
                            id="ip_address"
                            v-model="createForm.ip_address"
                            required
                            placeholder="192.168.1.20"
                        />
                        <p
                            v-if="createForm.errors.ip_address"
                            class="text-sm text-red-600"
                        >
                            {{ createForm.errors.ip_address }}
                        </p>
                    </div>
                    <div class="grid gap-1">
                        <Label for="pool_url">Pool URL</Label>
                        <Input
                            id="pool_url"
                            v-model="createForm.pool_url"
                            required
                            :placeholder="poolUrlPlaceholder"
                        />
                        <p
                            v-if="createForm.errors.pool_url"
                            class="text-sm text-red-600"
                        >
                            {{ createForm.errors.pool_url }}
                        </p>
                    </div>
                    <div class="grid gap-1">
                        <Label for="worker_name">Worker name</Label>
                        <Input
                            id="worker_name"
                            v-model="createForm.worker_name"
                            required
                            placeholder="account.rig01"
                        />
                        <p
                            v-if="createForm.errors.worker_name"
                            class="text-sm text-red-600"
                        >
                            {{ createForm.errors.worker_name }}
                        </p>
                    </div>
                    <div class="md:col-span-2">
                        <Button type="submit" :disabled="createForm.processing"
                            >Add miner</Button
                        >
                    </div>
                </form>
            </section>

            <p v-if="miners.length === 0" class="text-muted-foreground">
                No miners yet.
            </p>

            <section
                v-for="miner in miners"
                :key="miner.id"
                class="rounded-xl border p-4"
            >
                <div
                    class="flex flex-wrap items-baseline justify-between gap-2"
                >
                    <h3 class="font-semibold">{{ miner.name }}</h3>
                    <span class="text-sm text-muted-foreground"
                        >{{ miner.ip_address }} · {{ miner.worker_name }}</span
                    >
                </div>

                <div
                    v-if="editingId !== miner.id"
                    class="mt-2 flex flex-wrap items-center gap-3"
                >
                    <code class="text-sm">{{ miner.pool_url }}</code>
                    <Button
                        variant="outline"
                        size="sm"
                        @click="startEdit(miner)"
                        >Change pool</Button
                    >
                </div>

                <form
                    v-else
                    class="mt-2 flex flex-wrap items-start gap-2"
                    @submit.prevent="savePool(miner)"
                >
                    <div class="grid min-w-72 flex-1 gap-1">
                        <Input
                            v-model="poolForm.pool_url"
                            required
                            aria-label="New pool URL"
                        />
                        <p
                            v-if="poolForm.errors.pool_url"
                            class="text-sm text-red-600"
                        >
                            {{ poolForm.errors.pool_url }}
                        </p>
                    </div>
                    <Button
                        type="submit"
                        size="sm"
                        :disabled="poolForm.processing"
                        >Save</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="editingId = null"
                        >Cancel</Button
                    >
                </form>

                <details v-if="miner.pool_changes.length" class="mt-3 text-sm">
                    <summary class="cursor-pointer text-muted-foreground">
                        Recent pool changes
                    </summary>
                    <ul class="mt-2 space-y-1">
                        <li
                            v-for="change in miner.pool_changes"
                            :key="change.id"
                        >
                            <span class="text-muted-foreground"
                                >{{ change.changed_at }} from
                                {{ change.ip_address }}:</span
                            >
                            <code>{{ change.old_pool_url }}</code> →
                            <code>{{ change.new_pool_url }}</code>
                        </li>
                    </ul>
                </details>
            </section>
        </div>
    </AppLayout>
</template>
