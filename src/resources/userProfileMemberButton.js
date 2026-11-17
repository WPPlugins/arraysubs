import domReady from "@wordpress/dom-ready";
import { __ } from "@wordpress/i18n";

const BUTTON_ID = "arraysubs-member-details-heading-link";
const LOGIN_BUTTON_ID = "arraysubs-login-as-user-heading-link";

const createMemberDetailsButton = (url) => {
  const button = document.createElement("a");

  button.id = BUTTON_ID;
  button.className = "page-title-action";
  button.href = url;
  button.textContent = __("Member Details", "arraysubs");

  return button;
};

domReady(() => {
  const memberDetailsUrl = window.arraySubsMemberInsight?.memberDetailsUrl;

  if (!memberDetailsUrl || document.getElementById(BUTTON_ID)) {
    return;
  }

  const heading = document.querySelector(".wrap > h1");

  if (!heading) {
    return;
  }

  const memberButton = createMemberDetailsButton(memberDetailsUrl);
  const loginButton = document.getElementById(LOGIN_BUTTON_ID);

  if (loginButton) {
    loginButton.insertAdjacentElement("beforebegin", memberButton);
    return;
  }

  heading.insertAdjacentElement("afterend", memberButton);

  let attempts = 0;
  const interval = window.setInterval(() => {
    attempts += 1;

    const refreshedLoginButton = document.getElementById(LOGIN_BUTTON_ID);
    const refreshedMemberButton = document.getElementById(BUTTON_ID);

    if (refreshedLoginButton && refreshedMemberButton) {
      refreshedLoginButton.insertAdjacentElement(
        "beforebegin",
        refreshedMemberButton,
      );
      window.clearInterval(interval);
      return;
    }

    if (attempts >= 12) {
      window.clearInterval(interval);
    }
  }, 50);
});
