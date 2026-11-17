module.exports = {
  rootDir: __dirname,
  testEnvironment: "jsdom",
  testMatch: ["**/confirm-dialog/__tests__/retry.test.jsx"],
  modulePathIgnorePatterns: ["<rootDir>/zip/"],
  moduleNameMapper: {
    "^@libs/(.*)$": "<rootDir>/src/resources/libs/$1",
    "^react(.*)$": "<rootDir>/node_modules/react$1",
    "\\.(scss|css)$": "<rootDir>/src/resources/libs/confirm-dialog/__tests__/styleMock.js",
  },
  transform: {
    "^.+\\.[jt]sx?$": [require.resolve("babel-jest"), {
      presets: [require.resolve("@wordpress/babel-preset-default")],
    }],
  },
};
