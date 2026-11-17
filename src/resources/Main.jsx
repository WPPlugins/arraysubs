// Set webpack public path at runtime for chunk loading
// This MUST be the very first thing before any imports
if (window.arraySubs !== undefined && window.arraySubs.publicPath) {
  __webpack_public_path__ = window.arraySubs.publicPath;
}
import React, {
  lazy,
  Suspense,
  useEffect,
  useLayoutEffect,
} from "react";
import ReactDOM from "react-dom/client";
import {
  HashRouter as Router,
  Routes,
  Route,
  Navigate,
  Outlet,
  useLocation,
} from "react-router-dom";
import { __ } from "@wordpress/i18n";
import "@scss/main/index.scss";
import "@libs/form-builder/scss/form-builder.scss";
import "@libs/toast/toast.scss";
import useAdminMenuSync from "@/hooks/useAdminMenuSync";
import { useTrackRouteHistory } from "@/hooks/useRouteHistory";
import { PageSubtitleProvider } from "@/components/DefaultPageLayout";
import TranslationConflictNotice from "@/components/TranslationConflictNotice";
import { getRouteVisiblity } from "@libs/menu-visibility";
import { beginApiCacheVisit, installApiCache } from "@libs/api-cache";
import useRouteLoadingCursor, {
  installRouteLoadingCursor,
} from "@/hooks/useRouteLoadingCursor";
import PageLoader from "@/components/PageLoader";

// Lazy load pages

// Settings pages
const GeneralSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/GeneralSettings.jsx"),
);
const EmailSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/EmailSettings.jsx"),
);
const WebhooksPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/Webhooks/index.jsx"));
const WebhooksHowToPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/Webhooks/HowToPage.jsx"));
const CancellationFlowPage = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/CancellationFlow/index.jsx"),
);
const RenewalFlowPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/RenewalFlow/index.jsx"));
const PlanSwitchingSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/PlanSwitchingSettings.jsx"),
);
const RefundsSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/RefundsSettings.jsx"),
);
const FeatureManagerSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/FeatureManagerSettings.jsx"),
);
const ContentGatePage = lazy(() => import(/* webpackPrefetch: true */ "./pages/ContentGate.jsx"));
const StoreCreditSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/StoreCredit/StoreCreditSettings.jsx"),
);
const SkipPauseSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/SkipPauseSettings.jsx"),
);
const ToolkitSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/ToolkitSettings.jsx"),
);
const Integrations = lazy(() => import(/* webpackPrefetch: true */ "./pages/Integrations.jsx"));
const ProfileFieldsSettings = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/ProfileFieldsSettings.jsx"),
);
const MyAccountEditor = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/ProfileBuilder/MyAccountEditor.jsx"),
);
const GatewayHealthDashboard = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Settings/GatewayHealthDashboard.jsx"),
);

// Modules page
const ModulesPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/Modules/index.jsx"));

// Store Credit pages
const StoreCreditManagement = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/StoreCredit/StoreCreditManagement.jsx"),
);
const CreditHistory = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/StoreCredit/CreditHistory.jsx"),
);

// Members Access pages
const MembersAccessPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/MembersAccess/index.jsx"));
const RoleMappingRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/RoleMappingRulesTab.jsx"),
);
const UrlRulesTab = lazy(() => import(/* webpackPrefetch: true */ "./pages/MembersAccess/UrlRulesTab.jsx"));
const CptRulesTab = lazy(() => import(/* webpackPrefetch: true */ "./pages/MembersAccess/CptRulesTab.jsx"));
const DiscountRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/DiscountRulesTab.jsx"),
);
const EcommerceRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/EcommerceRulesTab.jsx"),
);
const DownloadsRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/DownloadsRulesTab.jsx"),
);
const CommentRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/CommentRulesTab.jsx"),
);
const PurchaseLimitRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/PurchaseLimitRulesTab.jsx"),
);
const MemberStylingPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/MemberStyling/index.jsx"));
const LoginLimitRulesTab = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/LoginLimitRulesTab.jsx"),
);
const AccessRuleConflicts = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/AccessRuleConflicts.jsx"),
);
const ManageMembers = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/MembersAccess/ManageMembers.jsx"),
);
const Shortcodes = lazy(() => import(/* webpackPrefetch: true */ "./pages/Shortcodes.jsx"));
const ForDevelopersPage = lazy(() => import(/* webpackPrefetch: true */ "./pages/Shortcodes/ForDevelopersPage.jsx"));
const ActivityAudits = lazy(() => import(/* webpackPrefetch: true */ "./pages/Audits/ActivityAudits.jsx"));
const RenewalFailures = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Audits/RenewalFailures.jsx"),
);
const PortalActionFailures = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Audits/PortalActionFailures.jsx"),
);
const ScheduledJobLogs = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Audits/ScheduledJobLogs.jsx"),
);
const WebhookAudit = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/Audits/WebhookAudit/index.jsx"),
);
const LoggingSettings = lazy(() => import(/* webpackPrefetch: true */ "./pages/Audits/LoggingSettings.jsx"));

// Checkout Builder
const CheckoutBuilder = lazy(() => import(/* webpackPrefetch: true */ "./pages/CheckoutBuilder/index.jsx"));

const Help = lazy(() => import(/* webpackPrefetch: true */ "./pages/Help.jsx"));
const License = lazy(() => import(/* webpackPrefetch: true */ "./pages/License.jsx"));
const EasySetup = lazy(() => import(/* webpackPrefetch: true */ "./pages/EasySetup/index.jsx"));
import QuickProductHost from "./components/quick-product/QuickProductHost";
import ModuleGate from "./components/ModuleGate";
const Overview = lazy(() => import(/* webpackPrefetch: true */ "./pages/Overview/index.jsx"));
const YouMayNeed = lazy(() => import(/* webpackPrefetch: true */ "./pages/YouMayNeed.jsx"));

// Subscription pages
const SubscriptionPlans = lazy(() => import(/* webpackPrefetch: true */ "./pages/SubscriptionPlans/index.jsx"));
const SubscriptionsList = lazy(() => import(/* webpackPrefetch: true */ "./pages/SubscriptionsList.jsx"));
const SubscriptionForm = lazy(() => import(/* webpackPrefetch: true */ "./pages/SubscriptionForm.jsx"));
const SubscriptionEdit = lazy(() => import(/* webpackPrefetch: true */ "./pages/SubscriptionEdit.jsx"));
const SubscriptionDetail = lazy(() => import(/* webpackPrefetch: true */ "./pages/SubscriptionDetail.jsx"));
const SubscriptionFeatureLog = lazy(() =>
  import(/* webpackPrefetch: true */ "./pages/SubscriptionFeatureLog.jsx"),
);

const hasLoadedFeature = (fragment) => {
  const classes = window.arraySubs?.liveBootClasses || [];
  return classes.some((cls) => cls.includes(fragment));
};

const ACTION_CONTAINER_SELECTOR = ".arraysubs-bottom-fixed-actions";
const ACTION_LEFT_CSS_VAR = "--arraysubs-actions-left";
const ACTION_RIGHT_CSS_VAR = "--arraysubs-actions-right";
const ACTION_HEIGHT_CSS_VAR = "--arraysubs-actions-height";

const clearActionOffsets = () => {
  document.documentElement.style.removeProperty(ACTION_LEFT_CSS_VAR);
  document.documentElement.style.removeProperty(ACTION_RIGHT_CSS_VAR);
  document.documentElement.style.removeProperty(ACTION_HEIGHT_CSS_VAR);
};

const updateActionOffsets = () => {
  const actionContainer = document.querySelector(ACTION_CONTAINER_SELECTOR);

  if (!actionContainer) {
    clearActionOffsets();
    return null;
  }

  const { left, right } = actionContainer.getBoundingClientRect();
  const leftPos = Math.max(left, 0);
  const rightPos = Math.max(window.innerWidth - right, 0);

  document.documentElement.style.setProperty(
    ACTION_LEFT_CSS_VAR,
    `${leftPos}px`,
  );
  document.documentElement.style.setProperty(
    ACTION_RIGHT_CSS_VAR,
    `${rightPos}px`,
  );

  // The spacer must reserve exactly what the fixed bar occupies. A hardcoded
  // height leaves the last controls of the page underneath it, so buttons near
  // the bottom receive clicks meant for the page.
  const fixedBar = actionContainer.firstElementChild;

  if (fixedBar) {
    const barHeight = Math.ceil(fixedBar.getBoundingClientRect().height);

    if (barHeight > 0) {
      document.documentElement.style.setProperty(
        ACTION_HEIGHT_CSS_VAR,
        `${barHeight}px`,
      );
    }
  }

  return actionContainer;
};

// Polylang's admin bar language switcher reloads this page without its hash
// route; remember the screen so the reload reopens it.
const LAST_ROUTE_KEY = "arraysubs:last-route";

const restoreRouteAfterLanguageSwitch = () => {
  try {
    const { hash, pathname, search } = window.location;
    if (new URLSearchParams(search).has("lang") && (!hash || hash === "#" || hash === "#/")) {
      const route = window.sessionStorage.getItem(LAST_ROUTE_KEY);
      if (route && route.startsWith("/")) {
        window.history.replaceState(window.history.state, "", `${pathname}${search}#${route}`);
      }
    }
  } catch (error) {
    // Storage can be unavailable; the app then opens its default screen.
  }
};

const MainContent = () => {
  useAdminMenuSync();
  useTrackRouteHistory();
  const location = useLocation();

  useEffect(() => {
    try {
      window.sessionStorage.setItem(LAST_ROUTE_KEY, `${location.pathname}${location.search}`);
    } catch (error) {
      // Not remembering the screen only affects the language-switch reload.
    }
  }, [location.pathname, location.search]);
  const hasMultiLoginPrevention = hasLoadedFeature("MultiLoginPrevention");

  useRouteLoadingCursor();

  useLayoutEffect(() => {
    // Runs before the new screen's effects request its data, so those
    // requests count as this visit when they read the API cache.
    beginApiCacheVisit(location.pathname);
    // Reset before painting the next page, including lazy-loaded Pro screens.
    window.scrollTo({ top: 0, left: 0, behavior: "instant" });
  }, [location.pathname]);

  useEffect(() => {
    const bodyClass = "arraysubs-pro-only-route";
    const menuItems = window.arraySubs?.menu?.items || [];
    const currentPath = location.pathname;
    const routeVisiblity = getRouteVisiblity(currentPath, menuItems);

    if (routeVisiblity === -1) {
      document.body.classList.add(bodyClass);

      return () => {
        document.body.classList.remove(bodyClass);
        clearActionOffsets();
      };
    }

    document.body.classList.remove(bodyClass);

    const appRoot =
      document.querySelector(".arraysubs-admin-page") || document.body;
    let animationFrameId = 0;
    let observedActionContainer = null;
    let actionResizeObserver = null;
    let layoutResizeObserver = null;
    let previousMenuHeights = "";
    const adminMenuWrap = document.getElementById("adminmenuwrap");

    const refreshAdminMenuLayout = () => {
      const menuHeights = [
        window.innerHeight,
        ...["wpwrap", "adminmenuwrap", "wpadminbar"].map(
          (id) =>
            document.getElementById(id)?.getBoundingClientRect().height || 0,
        ),
      ].join(",");

      if (menuHeights === previousMenuHeights) {
        return;
      }

      previousMenuHeights = menuHeights;
      // WordPress caches these heights before our lazy pages finish rendering.
      // Refresh its native pinning instead of overriding the sidebar's CSS.
      window.jQuery?.(document).trigger("wp-pin-menu");
    };

    const disconnectActionResizeObserver = () => {
      if (actionResizeObserver) {
        actionResizeObserver.disconnect();
        actionResizeObserver = null;
      }
    };

    const scheduleActionOffsetsUpdate = () => {
      if (animationFrameId) {
        window.cancelAnimationFrame(animationFrameId);
      }

      animationFrameId = window.requestAnimationFrame(() => {
        animationFrameId = 0;

        const nextActionContainer = updateActionOffsets();
        refreshAdminMenuLayout();

        if (nextActionContainer === observedActionContainer) {
          return;
        }

        disconnectActionResizeObserver();
        observedActionContainer = nextActionContainer;

        if (!window.ResizeObserver || !observedActionContainer) {
          return;
        }

        actionResizeObserver = new ResizeObserver(() => {
          scheduleActionOffsetsUpdate();
        });
        actionResizeObserver.observe(observedActionContainer);
      });
    };

    scheduleActionOffsetsUpdate();

    const mutationObserver = new MutationObserver(() => {
      scheduleActionOffsetsUpdate();
    });

    mutationObserver.observe(appRoot, {
      childList: true,
      subtree: true,
    });

    window.addEventListener("resize", scheduleActionOffsetsUpdate);

    if (window.ResizeObserver) {
      layoutResizeObserver = new ResizeObserver(() => {
        scheduleActionOffsetsUpdate();
      });
      layoutResizeObserver.observe(appRoot);

      if (adminMenuWrap) {
        layoutResizeObserver.observe(adminMenuWrap);
      }
    }

    return () => {
      document.body.classList.remove(bodyClass);

      if (animationFrameId) {
        window.cancelAnimationFrame(animationFrameId);
      }

      window.removeEventListener("resize", scheduleActionOffsetsUpdate);
      mutationObserver.disconnect();
      disconnectActionResizeObserver();

      if (layoutResizeObserver) {
        layoutResizeObserver.disconnect();
      }

      clearActionOffsets();
    };
  }, [location.pathname]);

  return (
    <div
      className={`arraysubs-admin-page${
        location.pathname.startsWith("/settings/") ||
        location.pathname.startsWith("/renewal-flow/")
          ? " arraysubs-settings-page"
          : ""
      }`}
    >
      <PageLoader className="arraysubs-page-loader--route" />
      <QuickProductHost />
      <TranslationConflictNotice />
      <Suspense fallback={<PageLoader />}>
        <Routes>
          <Route path="/" element={<Navigate to="/overview" replace />} />

          <Route path="/overview" element={<Overview />} />

          {/* Modules */}
          <Route path="/modules" element={<ModulesPage />} />

          {/* Settings */}
          <Route path="/settings/general" element={<GeneralSettings />} />
          <Route path="/settings/emails" element={<EmailSettings />} />
          <Route
            path="/settings/plan-switching"
            element={<PlanSwitchingSettings />}
          />
          <Route path="/settings/refunds" element={<RefundsSettings />} />
          <Route
            path="/settings/feature-manager"
            element={
              <ModuleGate
                module="feature_manager"
                title={__("Feature Manager", "arraysubs")}
              >
                <FeatureManagerSettings />
              </ModuleGate>
            }
          />
          <Route path="/settings/content-gate" element={
              <ModuleGate module="member_access" title={__("Member Access & Content Gate", "arraysubs")}>
                <ContentGatePage />
              </ModuleGate>
            } />
          <Route
            path="/store-credit/settings"
            element={
              <ModuleGate
                module="store_credit"
                title={__("Store Credit", "arraysubs")}
              >
                <StoreCreditSettings />
              </ModuleGate>
            }
          />
          <Route path="/settings/skip-pause" element={<SkipPauseSettings />} />
          <Route path="/settings/toolkit" element={
              <ModuleGate module="toolkit" title={__("Toolkit", "arraysubs")}>
                <ToolkitSettings />
              </ModuleGate>
            } />
          <Route path="/integrations" element={<Integrations />} />
          {/* Profile Builder */}
          <Route
            path="/profile-builder/profile-form"
            element={
              <ModuleGate
                module="profile_builder"
                title={__("Profile Fields", "arraysubs")}
              >
                <ProfileFieldsSettings />
              </ModuleGate>
            }
          />
          <Route
            path="/profile-builder/my-account"
            element={
              <ModuleGate
                module="profile_builder"
                title={__("My Account Editor", "arraysubs")}
              >
                <MyAccountEditor />
              </ModuleGate>
            }
          />
          <Route
            path="/settings/gateways"
            element={<GatewayHealthDashboard />}
          />

          {/* Store Credit */}
          <Route
            path="/store-credit/:userId?"
            element={
              <ModuleGate
                module="store_credit"
                title={__("Store Credit", "arraysubs")}
              >
                <StoreCreditManagement />
              </ModuleGate>
            }
          />
          <Route
            path="/store-credit/history"
            element={
              <ModuleGate
                module="store_credit"
                title={__("Store Credit", "arraysubs")}
              >
                <CreditHistory />
              </ModuleGate>
            }
          />

          {/* Manage Members - Standalone page */}
          <Route path="/manage-members/:userId?" element={<ManageMembers />} />

          {/* Members Access - Flat Routes */}
          <Route element={
            <ModuleGate module="member_access" title={__("Member Access & Content Gate", "arraysubs")}>
              <Outlet />
            </ModuleGate>
          }>
          <Route path="/members-access" element={<MembersAccessPage />}>
            <Route index element={<RoleMappingRulesTab />} />
          </Route>
          <Route
            path="/members-access/discount-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<DiscountRulesTab />} />
          </Route>
          <Route
            path="/members-access/ecommerce-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<EcommerceRulesTab />} />
          </Route>
          <Route
            path="/members-access/url-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<UrlRulesTab />} />
          </Route>
          <Route
            path="/members-access/cpt-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<CptRulesTab />} />
          </Route>
          <Route
            path="/members-access/downloads-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<DownloadsRulesTab />} />
          </Route>
          <Route
            path="/members-access/comment-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<CommentRulesTab />} />
          </Route>
          <Route
            path="/members-access/purchase-limit-rules"
            element={<MembersAccessPage />}
          >
            <Route index element={<PurchaseLimitRulesTab />} />
          </Route>
          <Route
            path="/members-access/login-limit"
            element={<MembersAccessPage />}
          >
            <Route
              index
              element={
                hasMultiLoginPrevention ? (
                  <LoginLimitRulesTab />
                ) : (
                  <Navigate to="/members-access" replace />
                )
              }
            />
          </Route>
          </Route>
          {/* Member Styling (custom CSS + body classes) */}
          <Route path="/member-styling" element={
              <ModuleGate module="member_access" title={__("Member Access & Content Gate", "arraysubs")}>
                <MemberStylingPage />
              </ModuleGate>
            } />

          {/* Cancellation Flow */}
          <Route
            path="/cancellation-flow"
            element={
              <ModuleGate
                module="cancellation_flow"
                title={__("Cancellation Flow", "arraysubs")}
              >
                <CancellationFlowPage />
              </ModuleGate>
            }
          />

          {/* Renewal Flow */}
          <Route
            path="/renewal-flow"
            element={<Navigate to="/renewal-flow/grace-period" replace />}
          />
          <Route
            path="/renewal-flow/grace-period"
            element={<RenewalFlowPage section="grace-period" />}
          />
          <Route
            path="/renewal-flow/email-reminders"
            element={<RenewalFlowPage section="email-reminders" />}
          />
          <Route
            path="/renewal-flow/gateway-logs"
            element={<GatewayHealthDashboard showCronHealthNotice />}
          />
          <Route
            path="/renewal-flow/renewal-failures"
            element={<RenewalFailures />}
          />
          <Route
            path="/renewal-flow/settings"
            element={<RenewalFlowPage section="settings" />}
          />

          <Route path="/shortcodes" element={<Shortcodes />} />
          <Route path="/shortcodes/full-page" element={<Shortcodes guideSection="full-page" />} />
          <Route path="/shortcodes/gutenberg" element={<Shortcodes guideSection="gutenberg" />} />
          <Route path="/shortcodes/elementor" element={<Shortcodes guideSection="elementor" />} />
          <Route path="/shortcodes/php" element={<ForDevelopersPage />} />

          <Route
            path="/webhooks"
            element={
              <ModuleGate
                module="webhooks"
                title={__("Webhooks", "arraysubs")}
              >
                <WebhooksPage />
              </ModuleGate>
            }
          />
          <Route
            path="/webhooks/how-to"
            element={
              <ModuleGate
                module="webhooks"
                title={__("Webhooks", "arraysubs")}
              >
                <WebhooksHowToPage />
              </ModuleGate>
            }
          />

          <Route
            path="/audits/activity-audits"
            element={
              <ModuleGate
                module="audits"
                title={__("Activities", "arraysubs")}
              >
                <ActivityAudits />
              </ModuleGate>
            }
          />
          <Route
            path="/audits/renewal-failures"
            element={<RenewalFailures />}
          />
          <Route
            path="/audits/portal-action-failures"
            element={
              <ModuleGate
                module="audits"
                title={__("Portal Errors", "arraysubs")}
              >
                <PortalActionFailures />
              </ModuleGate>
            }
          />
          <Route
            path="/audits/access-rule-conflicts"
            element={
              <ModuleGate module="member_access" title={__("Member Access & Content Gate", "arraysubs")}>
                <AccessRuleConflicts />
              </ModuleGate>
            }
          />
          <Route
            path="/audits/scheduled-job-logs"
            element={
              <ModuleGate
                module="audits"
                title={__("Jobs", "arraysubs")}
              >
                <ScheduledJobLogs />
              </ModuleGate>
            }
          />
          {/* Gated by the Webhooks module, not Audits: Webhooks links here. */}
          <Route
            path="/audits/webhooks"
            element={
              <ModuleGate
                module="webhooks"
                title={__("Webhook Audit", "arraysubs")}
              >
                <WebhookAudit />
              </ModuleGate>
            }
          />
          <Route
            path="/audits/logging-settings"
            element={
              <ModuleGate
                module="audits"
                title={__("Logging Settings", "arraysubs")}
              >
                <LoggingSettings />
              </ModuleGate>
            }
          />

          {/* Checkout Builder */}
          <Route
            path="/checkout-builder"
            element={
              <ModuleGate
                module="checkout_builder"
                title={__("Checkout Builder", "arraysubs")}
              >
                <CheckoutBuilder />
              </ModuleGate>
            }
          />

          <Route path="/you-may-need" element={<YouMayNeed />} />

          <Route path="/license" element={<License />} />

          <Route path="/help" element={<Help />} />

          {/* Easy Setup */}
          <Route path="/easy-setup" element={<EasySetup />} />

          {/* Subscriptions */}
          <Route path="/plans" element={<SubscriptionPlans />} />
          <Route path="/subscriptions" element={<SubscriptionsList />} />
          <Route path="/subscriptions/form" element={<SubscriptionForm />} />
          <Route
            path="/subscriptions/edit/:id"
            element={<SubscriptionEdit />}
          />
          <Route
            path="/subscriptions/detail/:id"
            element={<SubscriptionDetail />}
          />
          <Route
            path="/subscriptions/feature-log"
            element={
              <ModuleGate
                module="feature_manager"
                title={__("Feature Manager", "arraysubs")}
              >
                <SubscriptionFeatureLog />
              </ModuleGate>
            }
          />
        </Routes>
      </Suspense>
    </div>
  );
};

// Find #wpbody, clear it, and create the root element
const wpbody = document.getElementById("wpbody");
restoreRouteAfterLanguageSwitch();
installApiCache();
installRouteLoadingCursor();

if (wpbody) {
  // Remove all children of #wpbody
  while (wpbody.firstChild) {
    wpbody.removeChild(wpbody.firstChild);
  }

  // Create the root element
  const rootElementId =
    window?.arraySubs?.env?.mainRootDomId || "arraysubs-main-root";
  const targetElement = document.createElement("div");
  targetElement.id = rootElementId;
  wpbody.appendChild(targetElement);

  // Create React root
  const root = ReactDOM.createRoot(targetElement);

  root.render(
    <React.StrictMode>
      {window.arraySubs !== undefined ? (
        <Router>
          <div id="wpbody-content">
            <div className="wrap">
              <PageSubtitleProvider>
                <MainContent />
              </PageSubtitleProvider>
            </div>
          </div>
        </Router>
      ) : (
        <div id="wpbody-content">
          <div className="wrap">
            <PageLoader />
          </div>
        </div>
      )}
    </React.StrictMode>,
  );
} else {
  console.error(__("Target element #wpbody not found.", "arraysubs"));
}
