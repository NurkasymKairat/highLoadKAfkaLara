import type { NewCallPayload } from './types'

const NAMES = ['Айгерим Сапарова', 'Данияр Ахметов', 'Мария Ковалёва', 'Ерлан Жумабеков', 'Анна Ли', 'Тимур Касымов']
const BUSINESSES = [
  'Стоматология, 3 кресла, хотят принимать записи 24/7',
  'Автосалон, интересует обзвон базы на тест-драйв',
  'Онлайн-школа английского, нужно квалифицировать заявки с лендинга',
  'Фитнес-клуб, хотят возвращать ушедших клиентов',
  'Клиника, 5 врачей, интересует годовой тариф',
]

function pick<T>(items: T[]): T {
  return items[Math.floor(Math.random() * items.length)]
}

function randomPhone(local: boolean): string {
  const d = () => Math.floor(Math.random() * 10)
  const operator = pick(['701', '702', '705', '707', '747', '777'])
  const rest = `${d()}${d()}${d()}${d()}${d()}${d()}${d()}`
  return local
    ? `8 (${operator}) ${rest.slice(0, 3)}-${rest.slice(3, 5)}-${rest.slice(5)}`
    : `+7 ${operator} ${rest.slice(0, 3)} ${rest.slice(3, 5)} ${rest.slice(5)}`
}

export function leadPreset(organizationId: string): NewCallPayload {
  const name = pick(NAMES)
  const summary = pick(BUSINESSES)
  const phone = randomPhone(false)
  return {
    organization_id: organizationId,
    phone,
    source: pick(['instagram_ads', 'website', 'whatsapp', '2gis']),
    duration_sec: 90 + Math.floor(Math.random() * 300),
    transcript: `Агент: Здравствуйте, это Obro! Подскажите, удобно говорить?\nКлиент: Да. ${summary}.\nАгент: Отлично, передам менеджеру — он перезвонит сегодня.`,
    lead: { name, phone: randomPhone(true), summary },
  }
}

export function noLeadPreset(organizationId: string): NewCallPayload {
  return {
    organization_id: organizationId,
    phone: randomPhone(false),
    source: pick(['cold_outbound', 'website']),
    duration_sec: 15 + Math.floor(Math.random() * 60),
    transcript: pick([
      'Агент: Здравствуйте, это Obro!\nКлиент: Ошиблись номером.',
      'Агент: Здравствуйте! Удобно говорить?\nКлиент: Нет, не интересно, спасибо.',
      'Агент: Добрый день!\nКлиент: Перезвоните через месяц.',
    ]),
    lead: null,
  }
}
