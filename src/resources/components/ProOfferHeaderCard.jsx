import React from "react";
import { ArrowRight, Sparkles } from "lucide-react";
import { getProOffer } from "./pro-offer";

const ProOfferHeaderCard = ({ placement }) => {
  const { title, action, href } = getProOffer(placement);

  return (
    <a
      className="arraysubs-header-offer"
      href={href}
      target="_blank"
      rel="noopener noreferrer"
      aria-label={action}
    >
      <span className="arraysubs-header-offer__icon" aria-hidden="true">
        <Sparkles size={18} />
      </span>
      <span className="arraysubs-header-offer__copy">
        <strong>{title}</strong>
      </span>
      <span className="arraysubs-header-offer__action">
        {action}
        <ArrowRight size={15} aria-hidden="true" />
      </span>
    </a>
  );
};

export default ProOfferHeaderCard;
