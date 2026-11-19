import { useLocation } from "react-router-dom";
import { useState } from "react";
import { documentationUrl } from "@libs/documentation";
import { getAdminGuides } from "@libs/admin-guides";
import AskAnythingDialog from "./AskAnythingDialog";
import DocumentationLinks from "./DocumentationLinks";

/** Contextual help stays available without leaving unsaved edits. */
const RelatedGuides = () => {
  const { pathname } = useLocation();
  const [isAssistantOpen, setIsAssistantOpen] = useState(false);
  const route = pathname.replace(/\/+$/, "") || "/";
  const guides = getAdminGuides(route).map(([path, label]) => ({
    path,
    href: documentationUrl(path),
    label,
  }));

  if (!guides.length) {
    return null;
  }

  return (
    <>
      <DocumentationLinks
        guides={guides}
        browseUrl={documentationUrl()}
        constrained={["/license", "/help", "/easy-setup"].includes(route)}
        onAskAnything={() => setIsAssistantOpen(true)}
      />
      <AskAnythingDialog
        isOpen={isAssistantOpen}
        onClose={() => setIsAssistantOpen(false)}
        docsUrl={documentationUrl("llms.txt", { tracked: false })}
        pageUrl={documentationUrl(guides[0]?.path, { tracked: false })}
      />
    </>
  );
};

export default RelatedGuides;
