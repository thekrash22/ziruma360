<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

interface Floor {
  id: number;
  uuid: string;
  building: string | null;
  building_uuid: string | null;
  floor_number: number;
  floor_type: string;
  floor_type_label: string;
  name: string | null;
  status: string;
  status_label: string;
}

interface PageProps {
  floor: Floor;
  floorTypes: Array<{
    value: string;
    label: string;
  }>;
  statuses: Array<{
    value: string;
    label: string;
  }>;
  canDeactivate: boolean;
}

const props = defineProps<PageProps>();

const form = useForm({
  floor_number: props.floor.floor_number,
  floor_type: props.floor.floor_type,
  name: props.floor.name ?? '',
  status: props.floor.status,
});

const submit = () => {
  form.put(route('floors.update', props.floor.uuid), {
    preserveScroll: true,
  });
};
</script>

<template>
  <Head title="Editar Piso" />

  <AppLayout>
    <div class="mb-6">
      <h2 class="text-title-md font-semibold text-gray-800 dark:text-white">
        Editar Piso
      </h2>
      <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
        Modifica los datos del piso {{ props.floor.floor_number }} de {{ props.floor.building ?? 'su edificio' }}.
      </p>
    </div>

    <div class="rounded-sm border border-stroke bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
      <form @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
          <!-- Número de piso -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Número <span class="text-red-500">*</span>
            </label>
            <input
              v-model="form.floor_number"
              type="number"
              step="1"
              required
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.floor_number" class="mt-1 text-xs text-red-500">{{ form.errors.floor_number }}</p>
            <p class="mt-1 text-xs text-gray-500">Negativo para sótanos (ej: -1). El edificio no se cambia.</p>
          </div>

          <!-- Tipo -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Tipo <span class="text-red-500">*</span>
            </label>
            <select
              v-model="form.floor_type"
              required
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            >
              <option v-for="floorType in props.floorTypes" :key="floorType.value" :value="floorType.value">
                {{ floorType.label }}
              </option>
            </select>
            <p v-if="form.errors.floor_type" class="mt-1 text-xs text-red-500">{{ form.errors.floor_type }}</p>
          </div>

          <!-- Nombre -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Nombre
            </label>
            <input
              v-model="form.name"
              type="text"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.name" class="mt-1 text-xs text-red-500">{{ form.errors.name }}</p>
          </div>

          <!-- Estado -->
          <div v-if="props.canDeactivate">
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Estado
            </label>
            <select
              v-model="form.status"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            >
              <option v-for="status in props.statuses" :key="status.value" :value="status.value">
                {{ status.label }}
              </option>
            </select>
            <p v-if="form.errors.status" class="mt-1 text-xs text-red-500">{{ form.errors.status }}</p>
            <p class="mt-1 text-xs text-gray-500">Desactivar conserva el piso y su historial.</p>
          </div>
        </div>

        <!-- Buttons -->
        <div class="mt-8 flex items-center justify-end gap-3 border-t border-gray-200 pt-6 dark:border-gray-800">
          <a
            :href="route('floors.index')"
            class="rounded-lg border border-gray-300 bg-white px-5 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700"
          >
            Cancelar
          </a>
          <button
            type="submit"
            :disabled="form.processing"
            class="rounded-lg bg-brand-500 px-5 py-2.5 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
          >
            Guardar Cambios
          </button>
        </div>
      </form>
    </div>
  </AppLayout>
</template>
