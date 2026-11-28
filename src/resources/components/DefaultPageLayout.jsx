import React, {
  createContext,
  useContext,
  useEffect,
  useLayoutEffect,
  useMemo,
  useState,
} from "react";
import TopHeader from "./TopHeader";
import RelatedGuides from "./RelatedGuides";

const PageSubtitleContext = createContext(null);

// Keep the last settled subtitle across route component unmounts.
export const PageSubtitleProvider = ({ children }) => {
  const [resolved, setResolved] = useState(null);
  const value = useMemo(() => ({ resolved, setResolved }), [resolved]);

  return (
    <PageSubtitleContext.Provider value={value}>
      {children}
    </PageSubtitleContext.Provider>
  );
};

/**
 * DefaultPageLayout - Common layout for all mainadmin pages
 *
 * @param {Object} props
 * @param {string} props.title - Page title (used as browser title)
 * @param {string} [props.subtitle] - Subtitle text
 * @param {React.ReactNode} [props.headerAside] - Optional action shown beside the subtitle
 * @param {React.ReactNode} [props.headerControls] - Optional controls shown on the right side of the header
 * @param {boolean} [props.loading] - Retain the previous subtitle while page data loads
 * @param {React.ReactNode} props.children - Page content
 */
const DefaultPageLayout = ({
  title,
  subtitle,
  headerAside,
  headerControls,
  loading = false,
  children,
}) => {
  const { resolved, setResolved } = useContext(PageSubtitleContext) || {};
  const visibleSubtitle = loading && resolved ? resolved.subtitle : subtitle;

  useLayoutEffect(() => {
    if (!loading && setResolved) {
      // An empty subtitle on a settled page intentionally clears the old one.
      setResolved((current) =>
        current && Object.is(current.subtitle, subtitle)
          ? current
          : { subtitle },
      );
    }
  }, [loading, subtitle, setResolved]);

  // Set browser page title
  useEffect(() => {
    if (title) {
      const appTitle = window?.arraySubs?.env?.appTitle || "ArraySubs";
      document.title = `${title} - ${appTitle}`;
    }
  }, [title]);

  return (
    <>
      {/* Top Header with tabs */}
      <TopHeader
        title={title}
        subtitle={visibleSubtitle}
        action={headerAside}
        aside={headerControls}
      />
      <main className="arraysubs-default-page-layout">
        <RelatedGuides />
        {/* Page Content */}
        <div className="arraysubs-page-content">{children}</div>
      </main>
    </>
  );
};

export default DefaultPageLayout;
