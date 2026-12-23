import { networkInterfaces } from 'node:os';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import { svelte } from '@sveltejs/vite-plugin-svelte';
import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins, loadEnv } from 'vite-plus';

const isSvelteCheck = process.argv.some((argument) =>
    argument.includes('svelte-check'),
);

if (isSvelteCheck) {
    process.env.LARAVEL_BYPASS_ENV_CHECK ??= '1';
}

const VIRTUAL_INTERFACE_PATTERN =
    /vEthernet|WSL|Hyper-V|Docker|VMware|VirtualBox/i;

function resolveHmrHost(configuredHost?: string): string {
    const trimmed = configuredHost?.trim();
    if (trimmed) {
        return trimmed.replace(/^https?:\/\//i, '').replace(/\/.*$/, '');
    }

    for (const [name, entries] of Object.entries(networkInterfaces())) {
        if (!entries || VIRTUAL_INTERFACE_PATTERN.test(name)) {
            continue;
        }

        for (const entry of entries) {
            if (
                entry.family === 'IPv4' &&
                !entry.internal &&
                !entry.address.startsWith('169.254.')
            ) {
                return entry.address;
            }
        }
    }

    return 'localhost';
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), 'VITE_');
    const hmrHost = resolveHmrHost(
        env.VITE_HMR_HOST ?? process.env.VITE_HMR_HOST,
    );

    return {
        plugins: lazyPlugins(() => [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.ts'],
                refresh: true,
                fonts: [
                    bunny('Instrument Sans', {
                        weights: [400, 500, 600],
                    }),
                ],
            }),
            inertia(),
            tailwindcss(),
            svelte(),
            wayfinder({
                formVariants: true,
            }),
        ]),
        server: {
            host: '0.0.0.0',
            hmr: {
                host: hmrHost,
            },
            cors: true,
            watch: {
                ignored: [
                    '**/.agents/**',
                    '**/.claude/**',
                    '**/.cursor/**',
                    '**/.junie/**',
                    '**/vendor/**',
                    '**/storage/**',
                    '**/bootstrap/cache/**',
                    '**/public/build/**',
                ],
            },
        },
        lint: {
            ignorePatterns: [
                'vendor/**',
                'node_modules/**',
                'public/**',
                'bootstrap/ssr/**',
                'tailwind.config.js',
                'resources/js/actions/**',
                'resources/js/components/ui/*',
                'resources/js/routes/**',
                'resources/js/wayfinder/**',
            ],
            options: {
                denyWarnings: true,
                typeAware: true,
            },
        },
        fmt: {
            printWidth: 80,
            tabWidth: 4,
            singleQuote: true,
            semi: true,
            singleAttributePerLine: false,
            htmlWhitespaceSensitivity: 'css',
            ignorePatterns: [
                '.github/**',
                'resources/js/components/ui/*',
                'resources/views/mail/*',
            ],
            sortTailwindcss: {
                functions: ['clsx', 'cn', 'cva'],
                stylesheet: 'resources/css/app.css',
            },
        },
    };
});
