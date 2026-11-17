import { NavLink, useLocation, useNavigate } from "react-router-dom";
import { __, sprintf } from "@wordpress/i18n";
import {
  findCurrentMenuGroup,
  getVisibleMenuItems,
} from "@libs/menu-visibility";

// Get menu items from PHP
const menuItems = getVisibleMenuItems(window.arraySubs?.menu?.items || []);

const TopHeader = ({ title, subtitle, action, aside }) => {
  const location = useLocation();
  const navigate = useNavigate();
  const currentPath = location.pathname;

  // Find current parent menu item based on path
  const currentParent = findCurrentMenuGroup(currentPath, menuItems);

  // Get child items for current section (only if parent has children)
  const childItems = (currentParent?.children || []).filter(
    (item) => item.show_in_tabs !== false,
  );
  const sectionTitle = currentParent?.title || title;
  const currentItem = childItems
    .filter(
      (item) =>
        item.path &&
        (currentPath === item.path || currentPath.startsWith(`${item.path}/`)),
    )
    .sort((a, b) => b.path.length - a.path.length)[0];
  // Translators: %s is the current admin section, such as Settings.
  const navigationLabel = sprintf(/* translators: %s: navigation group label. */ __("%s navigation", "arraysubs"), sectionTitle);

  const handleSectionChange = (event) => {
    const item = childItems.find((entry) => entry.id === event.target.value);
    if (item?.url) {
      window.location.assign(item.url);
    } else if (item?.path) {
      navigate(item.path);
    }
  };

  return (
    <header className="arraysubs-top-header">
      <div className="arraysubs-top-header__content">
        {childItems.length > 0 ? (
          <nav aria-label={navigationLabel}>
            <div className="arraysubs-top-header__mobile-navigation">
              <span className="arraysubs-top-header__section-title">
                {sectionTitle}
              </span>
              <select
                className="arraysubs-top-header__select"
                aria-label={navigationLabel}
                value={currentItem?.id || ""}
                onChange={handleSectionChange}
              >
                {!currentItem && (
                  <option value="" disabled>
                    {__("Choose a page", "arraysubs")}
                  </option>
                )}
                {childItems.map((item) => (
                  <option key={item.id} value={item.id}>
                    {item.title}
                  </option>
                ))}
              </select>
            </div>
            <ul className="arraysubs-tabs">
              {childItems.map((item) => {
                if (item.url) {
                  return (
                    <li key={item.id} className="arraysubs-tab">
                      <a className="arraysubs-tab-link" href={item.url}>
                        {item.title}
                      </a>
                    </li>
                  );
                }

                return (
                  <li key={item.id} className="arraysubs-tab">
                    <NavLink
                      to={item.path}
                      end
                      className={({ isActive }) =>
                        `arraysubs-tab-link ${
                          isActive ? "arraysubs-tab-link--active" : ""
                        }`
                      }
                    >
                      {item.title}
                    </NavLink>
                  </li>
                );
              })}
            </ul>
          </nav>
        ) : (
          <h1 className="arraysubs-top-header__title">{sectionTitle}</h1>
        )}

        {(subtitle || action) && (
          <div className="arraysubs-top-header__subtitle-row">
            {subtitle && <p className="arraysubs-page-subtitle">{subtitle}</p>}
            {action && (
              <span className="arraysubs-top-header__action">{action}</span>
            )}
          </div>
        )}
      </div>

      {aside && <div className="arraysubs-top-header__aside">{aside}</div>}
    </header>
  );
};

export default TopHeader;
