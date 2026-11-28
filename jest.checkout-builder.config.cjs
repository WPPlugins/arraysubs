// Checkout Builder admin editor tests.
// Run: npx wp-scripts test-unit-js -c jest.checkout-builder.config.cjs
module.exports = {
  rootDir: __dirname,
  testEnvironment: "jsdom",
  testMatch: ["**/pages/CheckoutBuilder/__tests__/**/*.test.[jt]s?(x)"],
  modulePathIgnorePatterns: ["<rootDir>/zip/"],
  // Mirror the webpack resolve aliases (webpack.config.js) so components
  // import the same modules in Jest as in the build.
  moduleNameMapper: {
    "\\.(scss|css)$": "<rootDir>/src/resources/libs/confirm-dialog/__tests__/styleMock.js",
    "^@libs/(.*)$": "<rootDir>/src/resources/libs/$1",
    "^@scss/(.*)$": "<rootDir>/src/resources/scss/$1",
    "^@/(.*)$": "<rootDir>/src/resources/$1",
    "^react(.*)$": "<rootDir>/node_modules/react$1",
  },
  transform: {
    "^.+\\.[jt]sx?$": [require.resolve("babel-jest"), {
      presets: [require.resolve("@wordpress/babel-preset-default")],
    }],
  },
};
