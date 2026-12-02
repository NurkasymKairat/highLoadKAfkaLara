<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { organizations, state } from '../lib/store'
import { createOrganization, orgName, renameOrganization } from '../lib/orgs'
import { toast } from '../lib/toasts'

const creating = ref(false)
const renaming = ref(false)
const name = ref('')
const input = ref<HTMLInputElement | null>(null)

async function startCreate(): Promise<void> {
  creating.value = true
  renaming.value = false
  name.value = ''
  await nextTick()
  input.value?.focus()
}

async function startRename(): Promise<void> {
  renaming.value = true
  creating.value = false
  name.value = orgName(state.organizationId)
  await nextTick()
  input.value?.select()
}

function submit(): void {
  if (creating.value) {
    const id = createOrganization(name.value)
    state.organizationId = id
    toast('success', 'Организация создана', `${orgName(id)} получит 100 стартовых минут при первом звонке`)
  } else if (renaming.value && name.value.trim()) {
    renameOrganization(state.organizationId, name.value)
  }
  cancel()
}

function cancel(): void {
  creating.value = false
  renaming.value = false
}

async function copyId(): Promise<void> {
  await navigator.clipboard?.writeText(state.organizationId)
  toast('info', 'UUID организации скопирован', state.organizationId, 2500)
}
</script>

<template>
  <section class="orgbar">
    <div class="orgbar__left">
      <label class="field field--inline">
        <span class="field__label">Организация</span>
        <select v-model="state.organizationId" class="select">
          <option value="">Все организации</option>
          <option v-for="org in organizations" :key="org.id" :value="org.id">
            {{ orgName(org.id) }}{{ org.account ? ` · ${org.account.balance_minutes} мин` : ' · новая' }}
          </option>
        </select>
      </label>

      <template v-if="state.organizationId && !creating && !renaming">
        <button class="chip" title="Скопировать UUID" @click="copyId">{{ state.organizationId }}</button>
        <button class="link" @click="startRename">Переименовать</button>
      </template>
    </div>

    <form v-if="creating || renaming" class="orgbar__form" @submit.prevent="submit" @keydown.esc="cancel">
      <input ref="input" v-model="name" class="input" :placeholder="creating ? 'Название, например «Клиника Здоровье»' : 'Новое название'" />
      <button class="btn btn--primary btn--sm" type="submit">{{ creating ? 'Создать' : 'Сохранить' }}</button>
      <button class="btn btn--ghost btn--sm" type="button" @click="cancel">Отмена</button>
    </form>
    <button v-else class="btn btn--ghost btn--sm" @click="startCreate">+ Организация</button>
  </section>
</template>
