<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

interface BuildingOption {
  id: number;
  uuid: string;
  name: string;
}

interface PageProps {
  buildings: BuildingOption[];
  floorTypes: Array<{
    value: string;
    label: string;
  }>;
  statuses: Array<{
    value: string;
    label: string;
  }>;
}

const props = defineProps<PageProps>();

const form = useForm({
  building_id: '' as number | string,
  floor_number: '' as number | string,
  floor_type: 'residential',
  name: '',
});

const submit = () => {
  form.post(route('floors.store'), {
    preserveScroll: true,
  });
};
</script>

<template>
  <Head title="Nuevo Piso" />

  <AppLayout>
    <div class="mb-6">
      <h2 class="text-title-md font-semibold text-gray-800 dark:text-white">
        Nuevo Piso
      </h2>
      <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
        Registra un piso de un edificio del conjunto. El número es único por edificio y los negativos son sótanos.
      </p>
    </div>

    <div class="rounded-sm border border-stroke bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
      <form @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
          <!-- Edificio -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Edificio <span class="text-red-500">*</span>
            </label>
            <select
              v-model="form.building_id"
              required
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            >
              <option value="" disabled>Selecciona un edificio</option>
              <option v-for="building in props.buildings" :key="building.uuid" :value="building.id">
                {{ building.name }}
              </option>
            </select>
            <p v-if="form.errors.building_id" class="mt-1 text-xs text-red-500">{{ form.errors.building_id }}</p>
          </div>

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
              placeholder="Ej: 3"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.floor_number" class="mt-1 text-xs text-red-500">{{ form.errors.floor_number }}</p>
            <p class="mt-1 text-xs text-gray-500">Negativo para sótanos (ej: -1).</p>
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
              placeholder="Ej: Piso 3"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.name" class="mt-1 text-xs text-red-500">{{ form.errors.name }}</p>
            <p class="mt-1 text-xs text-gray-500">Opcional. Si no se escribe, se muestra el número del piso.</p>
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
            Crear Piso
          </button>
        </div>
      </form>
    </div>
  </AppLayout>
</template>
