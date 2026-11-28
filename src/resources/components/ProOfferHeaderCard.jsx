import React, { useEffect, useState } from "react";
import { createInterpolateElement } from "@wordpress/element";
import { __ } from "@wordpress/i18n";
import { ArrowRight, Sparkles } from "lucide-react";
import { getProOffer } from "./pro-offer";

const saleEndsAt = Date.parse("2026-12-11T00:00:00+06:00");

const ProOfferHeaderCard = ({ placement }) => {
  const [saleActive, setSaleActive] = useState(() => Date.now() < saleEndsAt);

  useEffect(() => {
    let timer;
    function checkDeadline() {
      const remaining = saleEndsAt - Date.now();
      if (remaining <= 0) {
        setSaleActive(false);
        return;
      }
      timer = window.setTimeout(checkDeadline, Math.min(remaining, 2_147_483_647));
    }
    checkDeadline();
    return () => window.clearTimeout(timer);
  }, []);

  if (!saleActive) return null;
  const { action, href } = getProOffer(placement);

  return (
    <a
      className="arraysubs-header-offer"
      href={href}
      target="_blank"
      rel="noopener noreferrer"
    >
      <span className="arraysubs-header-offer__icon" aria-hidden="true">
        <Sparkles size={18} />
      </span>
      <span className="arraysubs-header-offer__copy">
        {createInterpolateElement(
          /* translators: The strong tags emphasize the discount. */
          __("Black Friday Sale till 10 Dec, <strong>75% OFF</strong>", "arraysubs"),
          { strong: <strong /> },
        )}
      </span>
      <span className="arraysubs-header-offer__action">
        {action}
        <ArrowRight size={15} aria-hidden="true" />
      </span>
    </a>
  );
};

export default ProOfferHeaderCard;
