import { useCallback, useLayoutEffect, useRef } from "react";

// Below this width the canvas stacks under the rule list and scrolls with it.
export const STACKED_LAYOUT_QUERY = "(max-width: 900px)";

// Space between the canvas and the page chrome it docks against.
const DOCK_GAP = 8;

const DOCK_TOP = "--arraysubs-rule-dock-top";
const DOCK_EXTEND = "--arraysubs-rule-dock-extend";
const CANVAS_HEIGHT = "--arraysubs-rule-canvas-height";
const STICKY_TOP = "--arraysubs-rule-sticky-top";
const STICKY_BOTTOM = "--arraysubs-rule-sticky-bottom";
const CANVAS_OFFSET = "--arraysubs-rule-canvas-offset";

// Lowest viewport edge an element occupies while it stays pinned on scroll.
const pinnedBottom = (element) => {
  if (!element) return 0;
  const { position, top } = getComputedStyle(element);
  if (position === "fixed") return element.getBoundingClientRect().bottom;
  if (position === "sticky") return (parseFloat(top) || 0) + element.offsetHeight;
  return 0;
};

/**
 * Makes the rule-flow canvas scroll-aware like the WordPress admin menu. A
 * canvas that fits between the sticky header and the fixed Save bar sticks
 * below the header. A taller one scrolls with the page, then sticks by its
 * bottom edge while scrolling down and by its top edge while scrolling up.
 *
 * Positioning stays native `position: sticky` (flow-editor.scss): the canvas
 * sticks inside a band derived from its height, so the browser pins it at
 * either edge without script. The only scroll work happens when the scroll
 * direction reverses: the canvas's in-flow offset is re-based on where it is
 * drawn, so the page carries it from there instead of from the band edge.
 *
 * Returns `reveal(behavior)`, which scrolls just enough to show the top of a
 * tall canvas, or all of a canvas that fits.
 */
export default function useStickyRuleFlow({ workspaceRef, trackRef, canvasRef }) {
  const revealRef = useRef(() => {});

  useLayoutEffect(() => {
    const workspace = workspaceRef.current;
    const track = trackRef.current;
    const canvas = canvasRef.current;
    if (!workspace || !track || !canvas) return undefined;

    const root = document.documentElement;
    const adminBar = document.getElementById("wpadminbar");
    const header = document.querySelector(".arraysubs-top-header");
    const bar = document.querySelector(
      ".arraysubs-bottom-fixed-actions",
    )?.firstElementChild;
    const stacked = window.matchMedia(STACKED_LAYOUT_QUERY);
    let dockTop = 0;
    let dockBottom = 0;
    let tall = false;
    let offset = 0;
    let maxOffset = 0;
    let lastScroll = window.scrollY;
    let direction = 0;
    let frame = 0;

    const setOffset = (value) => {
      const next = Math.min(Math.max(value, 0), Math.max(maxOffset, 0));
      if (Math.abs(next - offset) < 0.5) return;
      offset = next;
      track.style.setProperty(CANVAS_OFFSET, `${offset}px`);
    };

    // Re-base the canvas's in-flow position on where it is drawn right now.
    const anchor = () => {
      if (!tall || stacked.matches) return;
      setOffset(
        canvas.getBoundingClientRect().top - track.getBoundingClientRect().top,
      );
    };

    const measure = () => {
      frame = 0;
      const viewport = root.clientHeight;
      const barBox =
        bar && getComputedStyle(bar).position === "fixed"
          ? bar.getBoundingClientRect()
          : null;
      const height = canvas.offsetHeight;
      dockTop = Math.max(pinnedBottom(adminBar), pinnedBottom(header)) + DOCK_GAP;
      dockBottom = (barBox?.height ? barBox.top : viewport) - DOCK_GAP;
      tall = height > dockBottom - dockTop;

      // The workspace ends above the Save bar at maximum scroll. Extend the
      // track to where the dock bottom lands there, so the canvas stays docked
      // instead of being pushed under the header. Measured without the current
      // extension so it never feeds the document height it is derived from.
      workspace.style.setProperty(CANVAS_HEIGHT, `${height}px`);
      workspace.style.setProperty(DOCK_EXTEND, "0px");
      const area = workspace.getBoundingClientRect();
      const extend = Math.max(
        0,
        root.scrollHeight - (viewport - dockBottom) - (area.bottom + window.scrollY),
      );

      workspace.style.setProperty(DOCK_TOP, `${dockTop}px`);
      workspace.style.setProperty(DOCK_EXTEND, `${extend}px`);
      if (tall) {
        // Band: the bottom edge never rises above the Save bar and the top
        // edge never drops below the header.
        workspace.style.setProperty(STICKY_TOP, `${dockBottom - height}px`);
        workspace.style.setProperty(
          STICKY_BOTTOM,
          `${viewport - dockTop - height}px`,
        );
      } else {
        workspace.style.setProperty(STICKY_TOP, `${dockTop}px`);
        workspace.style.removeProperty(STICKY_BOTTOM);
      }

      maxOffset = area.height + extend - height;
      setOffset(tall && !stacked.matches ? offset : 0);
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(measure);
    };

    const onScroll = () => {
      const position = window.scrollY;
      const next = Math.sign(position - lastScroll);
      lastScroll = position;
      if (next && next !== direction) {
        direction = next;
        anchor();
      }
    };

    revealRef.current = (behavior) => {
      if (stacked.matches) return;
      measure();
      const box = canvas.getBoundingClientRect();
      let distance = 0;
      if (box.top < dockTop) {
        distance = box.top - dockTop;
      } else if (!tall && box.bottom > dockBottom) {
        distance = box.bottom - dockBottom;
      }
      if (Math.abs(distance) < 1) return;
      anchor();
      window.scrollBy({ top: distance, behavior });
    };

    // The rule list, canvas, header, Save bar, and page (notices above the
    // workspace, admin menu pinning) all change the geometry when they resize.
    const observer = new ResizeObserver(schedule);
    [
      workspace,
      canvas,
      header,
      bar,
      document.getElementById("wpbody-content"),
      document.getElementById("wpwrap"),
    ]
      .filter(Boolean)
      .forEach((element) => observer.observe(element));
    window.addEventListener("resize", schedule);
    window.addEventListener("scroll", onScroll, { passive: true });
    measure();

    return () => {
      if (frame) cancelAnimationFrame(frame);
      observer.disconnect();
      window.removeEventListener("resize", schedule);
      window.removeEventListener("scroll", onScroll);
      revealRef.current = () => {};
      [DOCK_TOP, DOCK_EXTEND, CANVAS_HEIGHT, STICKY_TOP, STICKY_BOTTOM].forEach(
        (name) => workspace.style.removeProperty(name),
      );
      track.style.removeProperty(CANVAS_OFFSET);
    };
  }, [workspaceRef, trackRef, canvasRef]);

  return useCallback((behavior) => revealRef.current(behavior), []);
}
