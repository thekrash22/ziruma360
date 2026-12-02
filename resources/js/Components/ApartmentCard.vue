<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

export interface ApartmentPayload {
  uuid: string;
  apartment_type_id: number | null;
  apartment_type: {
    id: number;
    code: string;
    name: string;
  } | null;
  bedrooms: number;
  bathrooms: number;
  operational_status: string;
  operational_status_label: string;
  short_term_rental_enabled: boolean;
  features: string[] | Record<string, unknown> | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface ApartmentTypeOption {
  id: number;
  code: string;
  name: string;
}

const props = defineProps<{
  unitUuid: string;
  /** `null` si la unidad no tiene apartamento. */
  apartment: ApartmentPayload | null;
  apartmentTypes: ApartmentTypeOption[];
  operationalStatuses: Array<{ value: string; label: string }>;
  canEdit: boolean;
}>();

const types = computed(() => props.apartmentTypes);
const statuses = computed(() => props.operationalStatuses);
const hasApartment = computed(() => props.apartment !== null);

/**
 * Las caracteristicas van en un textarea, una por linea.
 *
 * Una lista de textos se escribe tal cual (una linea por caracteristica) y
 * una estructura (una lista de objetos o un mapa) viaja como **JSON**, para
 * que el tipo de cada valor se conserve al editar. El servidor vuelve a
 * leerla como JSON cuando el texto la trae.
 */
const featuresToText = (features: ApartmentPayload['features']): string => {
  if (!features) return '';

  if (Array.isArray(features) && features.every((feature) => typeof feature === 'string')) {
    return features.join('\n');
  }

  return JSON.stringify(features);
};

const form = useForm({
  apartment_type_id: '' as number | string,
  bedrooms: 0,
  bathrooms: 0,
  operational_status: 'vacant',
  features: '',
});

const fillForm = (apartment: ApartmentPayload | null | undefined) => {
  form.apartment_type_id = apartment?.apartment_type_id ?? '';
  form.bedrooms = apartment?.bedrooms ?? 0;
  form.bathrooms = apartment?.bathrooms ?? 0;
  form.operational_status = apartment?.operational_status ?? 'vacant';
  form.features = featuresToText(apartment?.features ?? null);
};

watch(
  () => props.apartment,
  (apartment) => fillForm(apartment),
  { immediate: true, deep: true },
);

const submit = () => {
  // El formulario viaja con los datos del `useForm`: en Inertia el `post` y
  // el `put` reciben la url y las opciones, no los datos.
  if (hasApartment.value) {
    form.put(route('units.apartment.update', props.unitUuid), {
      preserveScroll: true,
    });

    return;
  }

  form.post(route('units.apartment.store', props.unitUuid), {
    preserveScroll: true,
  });
};

/**
 * La baja es una **desactivacion** (`operational_status = inactive`), nunca
 * un borrado: el recurso y su historial se quedan.
 */
const deactivate = () => {
  router.post(route('units.apartment.deactivate', props.unitUuid), {}, {
    preserveScroll: true,
  });
};

const statusColor = (status: string | null | undefined) => {
  const colors: Record<string, string> = {
    occupied: 'bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-300',
    vacant: 'bg-blue-100 text-blue-700 dark:bg-blue-900 dark:text-blue-300',
    under_works: 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900 dark:text-yellow-300',
    inactive: 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-300',
  };

  return colors[status ?? ''] || 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300';
};
</script>

<template>
  <div class="rounded-sm border border-stroke bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
    <div class="mb-4 flex items-center justify-between gap-3">
      <h3 class="text-sm font-semibold uppercase text-gray-500 dark:text-gray-400">
        Apartamento
      </h3>
      <span
        v-if="hasApartment"
        :class="['rounded-full px-2.5 py-0.5 text-xs font-medium', statusColor(props.apartment?.operational_status)]"
      >
        {{ props.apartment?.operational_status_label }}
      </span>
    </div>

    <template v-if="hasApartment && props.apartment">
      <dl class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Tipología</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ props.apartment.apartment_type?.name || '-' }}
          </dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Habitaciones</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ props.apartment.bedrooms }}
          </dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Baños</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ props.apartment.bathrooms }}
          </dd>
        </div>
        <div class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Estado operativo</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ props.apartment.operational_status_label }}
          </dd>
        </div>
        <!--
          El campo se muestra pero no se edita en el core (spec S141): lo
          opera el módulo de rentas cortas (A-4).
        -->
        <div class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Renta corta</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ props.apartment.short_term_rental_enabled ? 'Habilitada' : 'Deshabilitada' }}
          </dd>
        </div>
        <div v-if="props.apartment.features" class="flex justify-between gap-4">
          <dt class="text-sm text-gray-500 dark:text-gray-400">Características</dt>
          <dd class="text-sm font-medium text-gray-800 dark:text-white">
            {{ Array.isArray(props.apartment.features)
              ? props.apartment.features.join(', ')
              : JSON.stringify(props.apartment.features) }}
          </dd>
        </div>
      </dl>
    </template>

    <p v-else class="mb-6 text-sm text-gray-500 dark:text-gray-400">
      Esta unidad todavía no tiene apartamento.
    </p>

    <form v-if="props.canEdit" @submit.prevent="submit">
      <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <!-- Tipología -->
        <div>
          <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
            Tipología
          </label>
          <select
            v-model="form.apartment_type_id"
            class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          >
            <option value="">Sin tipología</option>
            <option v-for="type in types" :key="type.id" :value="type.id">
              {{ type.code }} · {{ type.name }}
            </option>
          </select>
          <p v-if="form.errors.apartment_type_id" class="mt-1 text-xs text-red-500">
            {{ form.errors.apartment_type_id }}
          </p>
        </div>

        <!-- Estado operativo -->
        <div>
          <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
            Estado operativo
          </label>
          <select
            v-model="form.operational_status"
            class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          >
            <option v-for="status in statuses" :key="status.value" :value="status.value">
              {{ status.label }}
            </option>
          </select>
          <p v-if="form.errors.operational_status" class="mt-1 text-xs text-red-500">
            {{ form.errors.operational_status }}
          </p>
        </div>

        <!-- Habitaciones -->
        <div>
          <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
            Habitaciones
          </label>
          <input
            v-model="form.bedrooms"
            type="number"
            min="0"
            max="50"
            class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          />
          <p v-if="form.errors.bedrooms" class="mt-1 text-xs text-red-500">{{ form.errors.bedrooms }}</p>
        </div>

        <!-- Baños -->
        <div>
          <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
            Baños
          </label>
          <input
            v-model="form.bathrooms"
            type="number"
            min="0"
            max="50"
            class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          />
          <p v-if="form.errors.bathrooms" class="mt-1 text-xs text-red-500">{{ form.errors.bathrooms }}</p>
        </div>

        <!-- Características -->
        <div class="md:col-span-2">
          <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
            Características
          </label>
          <textarea
            v-model="form.features"
            rows="3"
            placeholder="Una característica por línea."
            class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          ></textarea>
          <p v-if="form.errors.features" class="mt-1 text-xs text-red-500">{{ form.errors.features }}</p>
        </div>
      </div>

      <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-200 pt-6 dark:border-gray-800">
        <button
          v-if="hasApartment && props.apartment?.operational_status !== 'inactive'"
          type="button"
          :disabled="form.processing"
          @click="deactivate"
          class="rounded-lg border border-red-300 bg-white px-5 py-2.5 text-sm font-medium text-red-600 hover:bg-red-50 disabled:opacity-60 dark:border-red-700 dark:bg-gray-800 dark:text-red-400 dark:hover:bg-gray-700"
        >
          Desactivar
        </button>
        <button
          type="submit"
          :disabled="form.processing"
          class="rounded-lg bg-brand-500 px-5 py-2.5 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
        >
          {{ hasApartment ? 'Guardar Cambios' : 'Crear Apartamento' }}
        </button>
      </div>
    </form>
  </div>
</template>
