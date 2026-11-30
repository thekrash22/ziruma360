<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

interface ApartmentType {
  id: number;
  uuid: string;
  code: string;
  name: string;
  area_m2: string | null;
  coefficient: string | null;
  features: Record<string, unknown> | string[] | null;
  status: string;
  status_label: string;
}

interface PageProps {
  apartmentType: ApartmentType;
  statuses: Array<{
    value: string;
    label: string;
  }>;
  canDeactivate: boolean;
}

const props = defineProps<PageProps>();

// Las caracteristicas se escriben una por linea: el servidor las guarda
// como lista (o como mapa, si todas las lineas son "clave: valor").
//
// Un valor que no es un escalar (un objeto o una lista anidada) se escribe
// como JSON: si se interpolara tal cual, un objeto se volveria el texto
// "[object Object]" y al guardar la tipologia se deformaria su dato. Un
// texto con salto de linea tambien va como JSON (con comillas), porque el
// servidor parte el texto por lineas y una nota de dos lineas se
// convertiria en dos caracteristicas distintas.
const featureValueToText = (value: unknown): string => {
  if (typeof value === 'object' && value !== null) return JSON.stringify(value);

  if (typeof value === 'string' && (value.includes('\n') || value.includes('\r'))) {
    return JSON.stringify(value);
  }

  return String(value);
};

const featuresToText = (features: ApartmentType['features']): string => {
  if (!features) return '';

  if (Array.isArray(features)) {
    return features.map(featureValueToText).join('\n');
  }

  return Object.entries(features)
    .map(([key, value]) => `${key}: ${featureValueToText(value)}`)
    .join('\n');
};

const form = useForm({
  code: props.apartmentType.code,
  name: props.apartmentType.name,
  area_m2: props.apartmentType.area_m2 ?? '',
  coefficient: props.apartmentType.coefficient ?? '',
  features: featuresToText(props.apartmentType.features),
  status: props.apartmentType.status,
});

const submit = () => {
  form.put(route('apartment-types.update', props.apartmentType.uuid), {
    preserveScroll: true,
  });
};
</script>

<template>
  <Head title="Editar Tipología" />

  <AppLayout>
    <div class="mb-6">
      <h2 class="text-title-md font-semibold text-gray-800 dark:text-white">
        Editar Tipología
      </h2>
      <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
        Modifica los datos de referencia de la tipología {{ props.apartmentType.code }}.
      </p>
    </div>

    <div class="rounded-sm border border-stroke bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
      <form @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
          <!-- Código -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Código <span class="text-red-500">*</span>
            </label>
            <input
              v-model="form.code"
              type="text"
              required
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.code" class="mt-1 text-xs text-red-500">{{ form.errors.code }}</p>
          </div>

          <!-- Nombre -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Nombre <span class="text-red-500">*</span>
            </label>
            <input
              v-model="form.name"
              type="text"
              required
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.name" class="mt-1 text-xs text-red-500">{{ form.errors.name }}</p>
          </div>

          <!-- Área -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Área (m²)
            </label>
            <input
              v-model="form.area_m2"
              type="number"
              step="0.01"
              min="0"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.area_m2" class="mt-1 text-xs text-red-500">{{ form.errors.area_m2 }}</p>
          </div>

          <!-- Coeficiente -->
          <div>
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Coeficiente
            </label>
            <input
              v-model="form.coefficient"
              type="number"
              step="0.000001"
              min="0"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.coefficient" class="mt-1 text-xs text-red-500">{{ form.errors.coefficient }}</p>
          </div>

          <!-- Características -->
          <div class="md:col-span-2">
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Características
            </label>
            <textarea
              v-model="form.features"
              rows="4"
              placeholder="Una característica por línea."
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.features" class="mt-1 text-xs text-red-500">{{ form.errors.features }}</p>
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
            <p class="mt-1 text-xs text-gray-500">Desactivar conserva la tipología y su historial.</p>
          </div>
        </div>

        <!-- Buttons -->
        <div class="mt-8 flex items-center justify-end gap-3 border-t border-gray-200 pt-6 dark:border-gray-800">
          <a
            :href="route('apartment-types.index')"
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
