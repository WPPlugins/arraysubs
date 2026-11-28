// WordPress webpack config.
const defaultConfig = require("@wordpress/scripts/config/webpack.config");

// Plugins.
const RemoveEmptyScriptsPlugin = require("webpack-remove-empty-scripts");
const BrowserSyncPlugin = require("browser-sync-webpack-plugin");
const MiniCSSExtractPlugin = require("mini-css-extract-plugin");
const webpack = require("webpack");
const TranslationManifestPlugin = require("./workflow-scripts/webpack-i18n-manifest");
require("dotenv").config();

// Utilities.
const path = require("path");
const fs = require("fs");

const isHot = process.env.WEBPACK_HOT === "1";

// Async CSS chunks (e.g. lazy-loaded route bundles) inherit
// "[name].css" from @wordpress/scripts, so the filename never changes
// between rebuilds and any CDN in front of the site keeps serving the
// stale chunk. Add contenthash for those non-entry chunks while keeping
// the stable filename for entry CSS that PHP enqueues with ?ver=hash.
const cssChunkFilename = isHot
  ? "[name].chunk.css"
  : "[name].[contenthash:8].chunk.css";

module.exports = {
  ...defaultConfig,
  performance: {
    hints: false,
  },

  stats: {
    assets: true,
    modules: true,
    entrypoints: true,
    chunks: true,
    children: true,
    warnings: true,
    hash: true,
    version: true,
    timings: true,
    builtAt: true,
  },

  ignoreWarnings: [
    {
      module: /\.scss$/,
      message: /Sass @import rules are deprecated/,
    },
    /Deprecation Warning/,
  ],

  module: {
    ...defaultConfig.module,
    rules: [
      ...defaultConfig.module.rules.map((rule) => {
        // Find and update sass-loader configuration
        if (
          rule.use &&
          Array.isArray(rule.use) &&
          rule.use.some((loader) =>
            typeof loader === "object" && loader.loader
              ? loader.loader.includes("sass-loader")
              : false,
          )
        ) {
          return {
            ...rule,
            use: rule.use.map((loader) => {
              if (
                typeof loader === "object" &&
                loader.loader &&
                loader.loader.includes("sass-loader")
              ) {
                return {
                  ...loader,
                  options: {
                    ...loader.options,
                    sassOptions: {
                      ...loader.options?.sassOptions,
                      quietDeps: true, // Suppress deprecation warnings
                      silenceDeprecations: ["import"], // Silence @import warnings
                    },
                  },
                };
              }
              return loader;
            }),
          };
        }
        return rule;
      }),
    ],
  },

  resolve: {
    ...defaultConfig.resolve,
    alias: {
      "@": path.resolve(process.cwd(), "src/resources"),
      "@libs": path.resolve(process.cwd(), "src/resources/libs"),
      "@scss": path.resolve(process.cwd(), "src/resources/scss"),
    },
    extensions: [".js", ".jsx", ".scss", ".json"],
  },

  output: {
    ...defaultConfig.output,
    path: path.resolve(process.cwd(), "public/build"),
    filename: "[name].js",
    chunkFilename: isHot
      ? "[name].chunk.js"
      : "[name].[contenthash:8].chunk.js",
    publicPath: "auto", // this stays auto — runtime will override it
  },

  entry: {
    "admin/mainadmin": path.resolve(process.cwd(), "src/resources/Main.jsx"),
    "admin/offboarding": path.resolve(process.cwd(), "src/resources/offboarding.jsx"),
    "admin/customer-member-links": path.resolve(
      process.cwd(),
      "src/resources/customerMemberLinks.js",
    ),
    "admin/user-profile-member-button": path.resolve(
      process.cwd(),
      "src/resources/userProfileMemberButton.js",
    ),
    "admin/product-edit-page": path.resolve(
      process.cwd(),
      "src/resources/productEditPage.js",
    ),
    "admin/email-placeholders": path.resolve(
      process.cwd(),
      "src/resources/email-placeholders.js",
    ),
    "customer-portal": path.resolve(
      process.cwd(),
      "src/resources/customerPortal.js",
    ),
    "automatic-payments-portal": path.resolve(
      process.cwd(),
      "src/resources/automaticPaymentsPortal.js",
    ),
    "admin/stripe-settings": path.resolve(
      process.cwd(),
      "src/resources/stripeSettings.js",
    ),
    "paddle-checkout": path.resolve(
      process.cwd(),
      "src/resources/paddleCheckout.js",
    ),
    "paddle-checkout-blocks": path.resolve(
      process.cwd(),
      "src/resources/paddleCheckoutBlocks.js",
    ),
    "paypal-checkout-blocks": path.resolve(
      process.cwd(),
      "src/resources/paypalCheckoutBlocks.js",
    ),
    "members-access-denied": path.resolve(
      process.cwd(),
      "src/resources/membersAccessDenied.js",
    ),
    "member-discount": path.resolve(
      process.cwd(),
      "src/resources/memberDiscount.js",
    ),
    "ecommerce-restriction": path.resolve(
      process.cwd(),
      "src/resources/ecommerceRestriction.js",
    ),
    "comment-restriction": path.resolve(
      process.cwd(),
      "src/resources/commentRestriction.js",
    ),
    "purchase-limit": path.resolve(
      process.cwd(),
      "src/resources/purchaseLimit.js",
    ),
    "subscription-variable-product": path.resolve(
      process.cwd(),
      "src/resources/subscriptionVariableProduct.js",
    ),
    "store-api-cart-subscription": path.resolve(
      process.cwd(),
      "src/resources/storeApiCartSubscription.js",
    ),
    "checkout-session-guard": path.resolve(
      process.cwd(),
      "src/resources/checkoutSessionGuard.js",
    ),
    "admin/subscription-box": path.resolve(
      process.cwd(),
      "src/resources/subscriptionBoxAdmin.js",
    ),
    "subscription-box-frontend": path.resolve(
      process.cwd(),
      "src/resources/subscriptionBoxFrontend.js",
    ),
    "admin/coupon-edit-page": path.resolve(
      process.cwd(),
      "src/resources/couponEditPage.js",
    ),
    "admin/login-as-user-admin": path.resolve(
      process.cwd(),
      "src/resources/loginAsUserAdmin.js",
    ),
    "admin/login-as-user-profile-btn": path.resolve(
      process.cwd(),
      "src/resources/loginAsUserProfileBtn.js",
    ),
    "login-as-user-frontend": path.resolve(
      process.cwd(),
      "src/resources/loginAsUserFrontend.js",
    ),
    boot: path.resolve(process.cwd(), "src/resources/Boot.jsx"),

    // Elementor editor: React host for the shared translate dialog, opened by the
    // "Translate message" button control.
    "admin/elementor-translate": path.resolve(
      process.cwd(),
      "src/resources/elementorTranslate.jsx",
    ),

    // Per-post access restriction: block-editor document sidebar panel and the
    // classic-editor side metabox. Both mount the same summary + modal.
    "admin/post-restriction-gutenberg": path.resolve(
      process.cwd(),
      "src/Features/MembersAccess/post-restriction/gutenberg.js",
    ),
    "admin/post-restriction-classic": path.resolve(
      process.cwd(),
      "src/Features/MembersAccess/post-restriction/classic.js",
    ),

    // Gutenberg "Restricted Content" block editor bundle. Emits
    // public/build/gutenberg/content-restricted.js (+ .asset.php / .css).
    // block.json + render.php stay in the feature source dir and are registered
    // from there; only this editor bundle is compiled.
    "gutenberg/content-restricted": path.resolve(
      process.cwd(),
      "src/Features/GutenbergIntegration/block/index.js",
    ),
  },

  optimization: {
    ...defaultConfig.optimization,
    // Don't create a separate runtime chunk - embed it in the entry
    runtimeChunk: false,
    // Name chunks after their source modules so translation catalog aliases
    // (workflow-scripts/webpack-i18n-manifest.js) stay stable across builds.
    chunkIds: "named",
    splitChunks: {
      chunks: "async", // Only split async (dynamic import) chunks
      minSize: 20000,
      maxAsyncRequests: 30,
      maxInitialRequests: 30,
      cacheGroups: {
        // Split large node_modules into separate chunk when imported dynamically
        defaultVendors: {
          test: /[\\/]node_modules[\\/]/,
          priority: -10,
          reuseExistingChunk: true,
          name(module) {
            // Get the name. E.g. node_modules/packageName/not/this/part.js
            const packageName = module.context.match(
              /[\\/]node_modules[\\/](.*?)([\\/]|$)/,
            )?.[1];
            return `vendors/${packageName?.replace("@", "")}`;
          },
        },
        default: {
          minChunks: 2,
          priority: -20,
          reuseExistingChunk: true,
        },
      },
    },
  },

  plugins: [
    new TranslationManifestPlugin(),
    // Replace the default MiniCSSExtractPlugin instance so async chunks
    // get a contenthash filename — otherwise CDN-cached chunk CSS can't
    // be invalidated between rebuilds.
    ...defaultConfig.plugins.map((plugin) => {
      if (plugin instanceof MiniCSSExtractPlugin) {
        return new MiniCSSExtractPlugin({
          filename: "[name].css",
          chunkFilename: cssChunkFilename,
        });
      }
      return plugin;
    }),
    new RemoveEmptyScriptsPlugin({
      stage: RemoveEmptyScriptsPlugin.STAGE_AFTER_PROCESS_PLUGINS,
    }),

    ...(isHot
      ? [
          new BrowserSyncPlugin({
            host: process.env.HOT_HOST || "localhost",
            port: process.env.HOT_PORT || 3005,
            open: "external",
            proxy: process.env.WP_PROXY || "http://localhost:8000",
            files: [
              "**/*.php",
              "**/*.scss",
              "**/*.css",
              "**/*.js",
              "build/**/*",
            ],
            watchEvents: ["change", "add", "unlink", "addDir", "unlinkDir"],
            notify: false,
            reloadDebounce: 0,
          }),
        ]
      : []),
  ],
};
