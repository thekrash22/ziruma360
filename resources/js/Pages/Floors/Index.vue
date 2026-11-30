<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';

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
  created_at: string | null;
}

interface BuildingOption {
  id: number;
  uuid: string;
  name: string;
}

interface PageProps {
  floors: {
    data: Floor[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: any[];
  };
  filters: {
    search?: string;
    status?: string;
    floor_type?: string;
    building?: string;
  };
  statuses: Array<{
    value: string;
    label: string;
  }>;
  floorTypes: Array<{
    value: string;
    label: string;
  }>;
  buildings: BuildingOption[];
  selectedBuilding: string | null;
  canCreate: boolean;
  canEdit: boolean;
  canDelete: boolean;
  flash?: {
    success?: string;
    error?: string;
  };
}

const props = defineProps<PageProps>();

const search = ref(props.filters.search || '');

const getStatusColor = (status: string) => {
  const colors: Record<string, string> = {
    active: 'bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-300',
    inactive: 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-300',
  };
  return colors[status] || 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300';
};

// El nombre del piso puede ser null: la pantalla muestra el numero del
// piso cuando no hay nombre.
const displayName = (floor: Floor): string => floor.name || `Piso ${floor.floor_number}`;

const navigateTo = (params: Record<string, string>) => {
  const query: Record<string, string> = {};

  if (params.search) query.search = params.search;
  if (params.status) query.status = params.status;
  if (params.floor_type) query.floor_type = params.floor_type;
  if (params.building) query.building = params.building;

  router.get(route('floors.index', query), {}, { preserveState: true, replace: true });
};

const handleSearch = () => {
  navigateTo({
    search: search.value,
    status: props.filters.status || '',
    floor_type: props.filters.floor_type || '',
    building: props.filters.building || '',
  });
};

const clearFilters = () => {
  search.value = '';
  router.get(route('floors.index'), {}, { preserveState: true, replace: true });
};

// La baja es una **desactivacion**: el piso se conserva con su historial
// (spec S130, S138).
const deactivate = (floor: Floor) => {
  if (!confirm(`¿Desactivar el piso ${floor.floor_number}? Se conserva con su historial.`)) {
    return;
  }

  router.post(route('floors.deactivate', floor.uuid), {}, { preserveScroll: true });
};
</script>

<template>
  <Head title="Pisos" />

  <AppLayout>
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
      <div>
        <h2 class="text-title-md font-semibold text-gray-800 dark:text-white">
          Pisos
        </h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
          Estructura física por pisos: edificio, número, tipo, nombre y estado. Los números negativos son sótanos.
        </p>
      </div>
      <a
        v-if="props.canCreate"
        :href="route('floors.create')"
        class="inline-flex items-center gap-2 rounded-lg bg-brand-500 px-4 py-2.5 text-sm font-medium text-white hover:bg-brand-600"
      >
        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Nuevo Piso
      </a>
    </div>

    <!-- Flash Messages -->
    <div v-if="props.flash?.success" class="mb-4 rounded-lg bg-green-50 p-4 text-sm text-green-700 dark:bg-green-900/30 dark:text-green-400">
      {{ props.flash.success }}
    </div>
    <div v-if="props.flash?.error" class="mb-4 rounded-lg bg-red-50 p-4 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-400">
      {{ props.flash.error }}
    </div>

    <!-- Search & Filters -->
    <div class="mb-6 rounded-sm border border-stroke bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
      <div class="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div class="flex-1">
          <div class="relative">
            <input
              v-model="search"
              type="text"
              placeholder="Buscar por nombre..."
              class="w-full rounded-lg border border-gray-300 bg-white py-2.5 pl-10 pr-4 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
              @keyup.enter="handleSearch"
            />
            <svg class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
          </div>
        </div>

        <select
          :value="props.filters.building"
          class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 focus:border-brand-500 focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          @change="navigateTo({ search: search, status: props.filters.status || '', floor_type: props.filters.floor_type || '', building: ($event.target as HTMLSelectElement).value })"
        >
          <option value="">Todos los edificios</option>
          <option v-for="building in props.buildings" :key="building.uuid" :value="building.uuid">
            {{ building.name }}
          </option>
        </select>

        <select
          :value="props.filters.floor_type"
          class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 focus:border-brand-500 focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          @change="navigateTo({ search: search, status: props.filters.status || '', floor_type: ($event.target as HTMLSelectElement).value, building: props.filters.building || '' })"
        >
          <option value="">Todos los tipos</option>
          <option v-for="floorType in props.floorTypes" :key="floorType.value" :value="floorType.value">
            {{ floorType.label }}
          </option>
        </select>

        <select
          :value="props.filters.status"
          class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 focus:border-brand-500 focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-white"
          @change="navigateTo({ search: search, status: ($event.target as HTMLSelectElement).value, floor_type: props.filters.floor_type || '', building: props.filters.building || '' })"
        >
          <option value="">Todos los estados</option>
          <option v-for="status in props.statuses" :key="status.value" :value="status.value">
            {{ status.label }}
          </option>
        </select>

        <button
          v-if="props.filters.search || props.filters.status || props.filters.floor_type || props.filters.building"
          @click="clearFilters"
          class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300"
        >
          Limpiar
          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
    </div>

    <!-- Table -->
    <div class="overflow-hidden rounded-sm border border-stroke bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">
      <div class="overflow-x-auto">
        <table class="w-full">
          <thead>
            <tr class="border-b border-gray-200 bg-gray-50 dark:border-gray-800 dark:bg-gray-800/50">
              <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Edificio
              </th>
              <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Piso
              </th>
              <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Tipo
              </th>
              <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Nombre
              </th>
              <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Estado
              </th>
              <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                Acciones
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
            <tr v-for="floor in props.floors.data" :key="floor.uuid" class="hover:bg-gray-50 dark:hover:bg-gray-800/50">
              <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                {{ floor.building ?? '-' }}
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-sm font-medium text-gray-800 dark:text-white">
                {{ floor.floor_number }}
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                {{ floor.floor_type_label }}
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-600 dark:text-gray-400">
                {{ displayName(floor) }}
              </td>
              <td class="whitespace-nowrap px-4 py-3">
                <span :class="['rounded-full px-2.5 py-0.5 text-xs font-medium', getStatusColor(floor.status)]">
                  {{ floor.status_label }}
                </span>
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-right">
                <div class="flex items-center justify-end gap-2">
                  <a
                    v-if="props.canEdit"
                    :href="route('floors.edit', floor.uuid)"
                    class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-300"
                    title="Editar"
                  >
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2.828 2.828 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                    </svg>
                  </a>
                  <button
                    v-if="props.canDelete && floor.status === 'active'"
                    class="rounded-lg p-1.5 text-red-500 hover:bg-red-50 dark:hover:bg-red-900/30"
                    title="Desactivar"
                    @click="deactivate(floor)"
                  >
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a2 2 0 00-1-1h-4a2 2 0 00-1 1v3M4 7h16" />
                    </svg>
                  </button>
                </div>
              </td>
            </tr>
            <tr v-if="props.floors.data.length === 0">
              <td colspan="6" class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                No se encontraron pisos.
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <div v-if="props.floors.last_page > 1" class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-3 dark:border-gray-800 dark:bg-gray-900">
        <div class="text-sm text-gray-500 dark:text-gray-400">
          Mostrando {{ props.floors.from }} a {{ props.floors.to }} de {{ props.floors.total }} resultados
        </div>
        <div class="flex gap-1">
          <a
            v-for="(link, index) in props.floors.links"
            :key="index"
            :href="link.url || '#'"
            :class="[
              'rounded-lg px-3 py-1.5 text-sm',
              link.active
                ? 'bg-brand-500 text-white'
                : 'text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800',
              !link.url ? 'opacity-50 pointer-events-none' : ''
            ]"
            v-html="link.label"
          />
        </div>
      </div>
    </div>
  </AppLayout>
</template>
