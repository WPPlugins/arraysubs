module.exports = {
  rootDir: __dirname,
  testEnvironment: "jsdom",
  testMatch: ["**/libs/__tests__/audit-cache.test.js"],
  modulePathIgnorePatterns: ["<rootDir>/zip/"],
  transform: {
    "^.+\\.[jt]sx?$": [require.resolve("babel-jest"), {
      presets: [require.resolve("@wordpress/babel-preset-default")],
    }],
  },
};
