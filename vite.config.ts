import { default as vitePluginVue } from "@vitejs/plugin-vue";
import laravelPlugin from "laravel-vite-plugin";
import { Features } from "lightningcss";
import { defaultAllowedOrigins, defineConfig, loadEnv } from "vite";
import { ViteImageOptimizer } from "vite-plugin-image-optimizer";
import vitePluginVueDevtools from "vite-plugin-vue-devtools";
import { aliases } from "./resources/build/aliases.ts";
/*
 * https://vite.dev/config/
 */
export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), "");

    return {
        /*
         * https://vite.dev/config/shared-options.html#root
         */
        // root: "resources/app",

        /*
         * https://vite.dev/config/shared-options.html#publicdir
         */
        // publicDir: path.resolve(__dirname, "resources/app/static/"),

        /*
         * https://vite.dev/config/shared-options.html#plugins
         */
        plugins: [
            // https://github.com/laravel/vite-plugin
            // https://laravel.com/docs/12.x/vite
            laravelPlugin({
                input: ["resources/app/main.ts"],
                refresh: true
            }),

            // https://github.com/vitejs/vite/tree/main/packages/plugin-vue
            vitePluginVue({
                template: {
                    transformAssetUrls: {
                        // The Vue plugin will re-write asset URLs, when referenced
                        // in Single File Components, to point to the Laravel web
                        // server. Setting this to `null` allows the Laravel plugin
                        // to instead re-write asset URLs to point to the Vite
                        // server instead.
                        base: null,

                        // The Vue plugin will parse absolute URLs and treat them
                        // as absolute paths to files on disk. Setting this to
                        // `false` will leave absolute URLs untouched so they can
                        // reference assets in the public directly as expected.
                        includeAbsolute: false
                    },
                    compilerOptions: {
                        isCustomElement: tag => tag.startsWith("media-")
                    }
                }
            }),

            // https://devtools.vuejs.org/
            // https://www.npmjs.com/package/vite-plugin-vue-devtools
            vitePluginVueDevtools(),

            // https://www.npmjs.com/package/vite-plugin-image-optimizer
            ViteImageOptimizer({
                test: /\.(jpe?g|png|webp|svg|avif)$/i,
                // Belt-and-braces: the icons in resources/app/assets/icons are never
                // served as individual files — resources/build/icons.ts already runs
                // svgo over each and merges them into storage/app/public/sprite.svg,
                // which app.blade.php inlines. Nothing imports them any more (the Dev
                // icon gallery gets its names from IconsController), so nothing should
                // reach this plugin; if a future import.meta.glob pulls them back into
                // the graph, this at least stops the redundant second svgo pass.
                exclude: /app[\\/]assets[\\/]icons[\\/]/,
                include: undefined,
                includePublic: true,
                logStats: true,
                ansiColors: true,
                svg: {
                    multipass: true,
                    plugins: [
                        {
                            name: "preset-default",
                            params: {
                                overrides: {
                                    cleanupNumericValues: false
                                },
                                cleanupIDs: {
                                    minify: false,
                                    remove: false
                                },
                                convertPathData: false
                            }
                        },
                        "sortAttrs",
                        {
                            name: "addAttributesToSVGElement",
                            params: {
                                attributes: [{ xmlns: "http://www.w3.org/2000/svg" }]
                            }
                        }
                    ]
                },
                png: {
                    // https://sharp.pixelplumbing.com/api-output#png
                    quality: 100
                },
                jpeg: {
                    // https://sharp.pixelplumbing.com/api-output#jpeg
                    quality: 60
                },
                jpg: {
                    // https://sharp.pixelplumbing.com/api-output#jpeg
                    quality: 60
                },
                webp: {
                    // https://sharp.pixelplumbing.com/api-output#webp
                    lossless: true
                },
                avif: {
                    // https://sharp.pixelplumbing.com/api-output#avif
                    lossless: true
                }
            })
        ],

        /*
         * https://vite.dev/config/shared-options.html#resolve-alias
         */
        resolve: {
            // shared with vitest.config.ts — see resources/build/aliases.ts
            alias: aliases
        },

        /*
         * LOAD-BEARING, NOT DECORATION — the whole themed palette depends on it.
         *
         * lightningcss IS the CSS transformer in this build, and left to itself it downlevels
         * `light-dark()` into a pair of custom properties. It emits them JUXTAPOSED with no
         * separator — `linear-gradient(…, var(--lightningcss-light,#02233e)var(--lightningcss-dark,#032d50), …)` —
         * which is not a valid colour, so the browser drops the ENTIRE declaration and computes
         * `background-image: none`. Every `light-dark()` in resources/app/styles/abstracts is
         * exposed to this, which is nearly every colour in the app.
         *
         * The failure is invisible in the build: it compiles clean, and the CSS is only wrong at
         * the point a browser parses it. What catches it is the E2E suite reading a computed
         * style (guest/header-controls.spec.ts asserts this exact gradient). Do not remove this
         * block on the grounds that Vite "only reads it under css.transformer" — measured, it
         * reads it here.
         */
        css: {
            lightningcss: {
                exclude: Features.LightDark
            }
        },

        build: {
            // outDir: path.resolve(__dirname, "public"),
            emptyOutDir: true
        },

        /*
         * The dev site on the LAN loads its frontend from this server too, in a browser that opted
         * in (App\Http\Middleware\UseLocalDevServer, docs/self-hosting/commands.md): its
         * DEV_SERVER_URL names http://localhost:5173, so the server listens on this machine alone
         * and never moves to the next free port. Docker's `vite` service passes --host instead,
         * because a container's loopback is its own.
         */
        server: {
            host: "localhost",
            port: 5173,
            strictPort: true,

            // Where the browser reaches this server when that is not where it listens: Docker's
            // published port (docker/app.env). Laravel writes it into public/hot.
            origin: env.VITE_SERVER_ORIGIN || undefined,

            // Which pages may read what this server sends: localhost ones (Vite's default) and an
            // HTTPS dev site on the LAN, whose name ends in `.local`. No other site may — a page
            // that can fetch from the dev server can read whatever it serves.
            cors: { origin: [defaultAllowedOrigins, /^https:\/\/[a-z0-9-]+(\.[a-z0-9-]+)*\.local$/u] },

            watch: {
                ignored: [
                    "**/vendor/**",
                    "**/storage/**",
                    "**/node_modules/**",
                    "**/public/build/**",
                    "**/public/storage/**"
                ]
            }
        }
    };
});
