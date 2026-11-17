import { __ } from "@wordpress/i18n";
import { Lock } from "lucide-react";

const ProOnlyMessage = () => {
  return (
    <div className="arraysubs-pro-only-message">
      <div className="arraysubs-pro-only-message__icon">
        <Lock size={48} />
      </div>
      <h2 className="arraysubs-pro-only-message__title">
        {__("Pro Feature", "arraysubs")}
      </h2>
      <p className="arraysubs-pro-only-message__description">
        {__(
          "This feature is available with ArraySubs Pro. Upgrade, or activate your ArraySubs Pro license, to use it.",
          "arraysubs",
        )}
      </p>
    </div>
  );
};

export default ProOnlyMessage;
