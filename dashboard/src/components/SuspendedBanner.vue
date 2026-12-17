<script setup lang="ts">
import { state } from '../lib/store'
import { orgName } from '../lib/orgs'

const props = defineProps<{ organizationId: string }>()
</script>

<template>
  <div v-if="state.suspended[props.organizationId]" class="alert" role="alert">
    <div>
      <div class="alert__title">Agent suspended · {{ orgName(props.organizationId) }}</div>
      <div class="alert__text">
        На балансе не хватило минут, поэтому billing-service отклонил списание (<code>billing.failed</code>),
        звонок помечен неоплаченным, и call-service приостановил агента: новые звонки отклоняются (HTTP 423).
        Пополните баланс кнопкой «Top up» в панели биллинга, после события <code>billing.topped_up</code> агент снова примет звонки.
      </div>
      <div class="alert__text muted">Ответ сервера: {{ state.suspended[props.organizationId] }}</div>
    </div>
  </div>
</template>
