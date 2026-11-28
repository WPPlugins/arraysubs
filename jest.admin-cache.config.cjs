module.exports = {
  rootDir: __dirname,
  testEnvironment: "jsdom",
  testMatch: [
    "**/libs/__tests__/api-cache.test.js",
    "**/libs/__tests__/money.test.js",
    "**/pages/Overview/__tests__/useOverview.test.js",
  ],
  modulePathIgnorePatterns: ["<rootDir>/zip/"],
  moduleNameMapper: {
    "^@libs/(.*)$": "<rootDir>/src/resources/libs/$1",
  },
  transform: {
    "^.+\\.[jt]sx?$": [require.resolve("babel-jest"), {
      presets: [require.resolve("@wordpress/babel-preset-default")],
    }],
  },
};
