import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig(({ mode }) => {
  const env = { ...process.env, ...loadEnv(mode, '..', '') }
  const services = {
    call: env.CALL_SERVICE_PORT ?? '8001',
    billing: env.BILLING_SERVICE_PORT ?? '8002',
    lead: env.LEAD_SERVICE_PORT ?? '8003',
    notification: env.NOTIFICATION_SERVICE_PORT ?? '8004',
  }

  const proxy: Record<string, object> = {}
  for (const [name, port] of Object.entries(services)) {
    proxy[`/api/${name}/`] = {
      target: `http://localhost:${port}`,
      rewrite: (path: string) => path.replace(`/api/${name}/`, '/api/'),
    }
    proxy[`/health/${name}`] = {
      target: `http://localhost:${port}`,
      rewrite: () => '/up',
    }
  }

  return {
    plugins: [vue()],
    server: { port: 5173, proxy },
    define: {
      __KAFKA_UI_PORT__: JSON.stringify(env.KAFKA_UI_PORT ?? '8080'),
    },
  }
})
