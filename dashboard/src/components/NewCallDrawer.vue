<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { api, ApiError } from '../lib/api'
import { leadPreset, noLeadPreset } from '../lib/demo'
import { billableMinutes, duration, SOURCES } from '../lib/format'
import { createOrganization, orgName } from '../lib/orgs'
import { organizations, openCall, refresh, state } from '../lib/store'
import { toast } from '../lib/toasts'
import Drawer from './Drawer.vue'
import SuspendedBanner from './SuspendedBanner.vue'

const initialOrg = state.organizationId || organizations.value[0]?.id || ''

const form = reactive({
  organization_id: initialOrg,
  phone: '',
  source: 'instagram_ads',
  duration_sec: 125,
  transcript: '',
  withLead: true,
  lead: { name: '', phone: '', summary: '' },
})

const errors = ref<Record<string, string[]>>({})
const submitting = ref(false)

function apply(preset: ReturnType<typeof leadPreset>): void {
  form.phone = preset.phone
  form.source = preset.source
  form.duration_sec = preset.duration_sec
  form.transcript = preset.transcript ?? ''
  form.withLead = preset.lead !== null
  form.lead = {
    name: preset.lead?.name ?? '',
    phone: preset.lead?.phone ?? '',
    summary: preset.lead?.summary ?? '',
  }
  errors.value = {}
}

apply(leadPreset(initialOrg))

const charge = computed(() => billableMinutes(Number(form.duration_sec) || 0))

function err(field: string): string | undefined {
  return errors.value[field]?.[0]
}

function close(): void {
  state.newCallOpen = false
}

async function submit(): Promise<void> {
  if (!form.organization_id) {
    form.organization_id = createOrganization('Демо-организация')
  }

  submitting.value = true
  errors.value = {}
  try {
    const { data } = await api.createCall({
      organization_id: form.organization_id,
      phone: form.phone,
      source: form.source,
      duration_sec: Number(form.duration_sec),
      transcript: form.transcript || null,
      lead: form.withLead
        ? { name: form.lead.name, phone: form.lead.phone || null, summary: form.lead.summary || null }
        : null,
    })
    toast('success', 'Звонок принят', `CallCompleted опубликован в Kafka · ${orgName(data.organization_id)}`)
    if (state.organizationId && state.organizationId !== data.organization_id) {
      state.organizationId = data.organization_id
    }
    close()
    openCall(data.id)
    void refresh()
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) {
      errors.value = e.errors
    } else if (e instanceof ApiError && e.status === 423) {
      // Компенсация саги: агент организации приостановлен, пока баланс не пополнят.
      state.suspended[form.organization_id] = e.message
      toast('error', 'Agent suspended', 'Не хватает минут. Пополните баланс (Top up) в панели биллинга.', 8000)
    } else {
      toast('error', 'Звонок не принят', e instanceof Error ? e.message : undefined)
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <Drawer title="Новый звонок" subtitle="Итог разговора от голосового агента → POST /api/calls" @close="close">
    <SuspendedBanner v-if="form.organization_id" :organization-id="form.organization_id" />
    <form id="new-call" class="form" @submit.prevent="submit">
      <div class="presets">
        <span class="muted small">Заполнить:</span>
        <button type="button" class="chip chip--btn" @click="apply(leadPreset(form.organization_id))">Звонок с лидом</button>
        <button type="button" class="chip chip--btn" @click="apply(noLeadPreset(form.organization_id))">Без лида</button>
      </div>

      <label class="field">
        <span class="field__label">Организация</span>
        <select v-model="form.organization_id" class="select">
          <option value="">+ Новая организация</option>
          <option v-for="org in organizations" :key="org.id" :value="org.id">{{ orgName(org.id) }}</option>
        </select>
        <span v-if="err('organization_id')" class="field__error">{{ err('organization_id') }}</span>
      </label>

      <div class="form__row">
        <label class="field">
          <span class="field__label">Телефон собеседника</span>
          <input v-model="form.phone" class="input mono" required />
          <span v-if="err('phone')" class="field__error">{{ err('phone') }}</span>
        </label>
        <label class="field">
          <span class="field__label">Источник</span>
          <select v-model="form.source" class="select">
            <option v-for="(label, value) in SOURCES" :key="value" :value="value">{{ label }}</option>
          </select>
        </label>
      </div>

      <label class="field">
        <span class="field__label">
          Длительность, сек
          <span class="muted">· {{ duration(Number(form.duration_sec) || 0) }} · спишется {{ charge }} мин</span>
        </span>
        <input v-model.number="form.duration_sec" class="input mono" type="number" min="0" max="86400" required />
        <span v-if="err('duration_sec')" class="field__error">{{ err('duration_sec') }}</span>
      </label>

      <label class="field">
        <span class="field__label">Транскрипт</span>
        <textarea v-model="form.transcript" class="input" rows="4" />
      </label>

      <label class="toggle">
        <input v-model="form.withLead" type="checkbox" />
        <span>Агент квалифицировал собеседника как лида</span>
      </label>

      <fieldset v-if="form.withLead" class="fieldset">
        <label class="field">
          <span class="field__label">Имя</span>
          <input v-model="form.lead.name" class="input" required />
          <span v-if="err('lead.name')" class="field__error">{{ err('lead.name') }}</span>
        </label>
        <label class="field">
          <span class="field__label">Телефон лида <span class="muted">· в любом формате, lead-service приведёт к E.164</span></span>
          <input v-model="form.lead.phone" class="input mono" />
        </label>
        <label class="field">
          <span class="field__label">Запрос клиента</span>
          <textarea v-model="form.lead.summary" class="input" rows="2" />
        </label>
      </fieldset>
    </form>

    <template #footer>
      <button class="btn btn--ghost" type="button" @click="close">Отмена</button>
      <button class="btn btn--primary" type="submit" form="new-call" :disabled="submitting">
        {{ submitting ? 'Отправка…' : 'Отправить звонок' }}
      </button>
    </template>
  </Drawer>
</template>
