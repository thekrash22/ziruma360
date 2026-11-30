<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({
  code: '',
  name: '',
  area_m2: '',
  coefficient: '',
  // Las caracteristicas se escriben una por linea: el servidor las guarda
  // como lista.
  features: '',
});

const submit = () => {
  form.post(route('apartment-types.store'), {
    preserveScroll: true,
  });
};
</script>

<template>
  <Head title="Nueva Tipología" />

  <AppLayout>
    <div class="mb-6">
      <h2 class="text-title-md font-semibold text-gray-800 dark:text-white">
        Nueva Tipología
      </h2>
      <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
        Registra un valor de referencia de apartamentos. El código es único por conjunto.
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
              placeholder="Ej: 2H"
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
              placeholder="Ej: 2 Habitaciones"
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
              placeholder="Ej: 75.50"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.area_m2" class="mt-1 text-xs text-red-500">{{ form.errors.area_m2 }}</p>
            <p class="mt-1 text-xs text-gray-500">Valor de referencia: no sustituye el área oficial de la unidad.</p>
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
              placeholder="Ej: 0.012500"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.coefficient" class="mt-1 text-xs text-red-500">{{ form.errors.coefficient }}</p>
            <p class="mt-1 text-xs text-gray-500">Valor de referencia: no sustituye el coeficiente oficial de la unidad.</p>
          </div>

          <!-- Características -->
          <div class="md:col-span-2">
            <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">
              Características
            </label>
            <textarea
              v-model="form.features"
              rows="4"
              placeholder="Una característica por línea.&#10;Ej:&#10;balcony&#10;parking"
              class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
            />
            <p v-if="form.errors.features" class="mt-1 text-xs text-red-500">{{ form.errors.features }}</p>
            <p class="mt-1 text-xs text-gray-500">Opcional. Se puede escribir "clave: valor" (por ejemplo "habitaciones: 2").</p>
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
            Crear Tipología
          </button>
        </div>
      </form>
    </div>
  </AppLayout>
</template>
