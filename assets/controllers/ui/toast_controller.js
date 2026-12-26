import { Controller } from "@hotwired/stimulus";
import { leave, motionIsOff } from "../../motion.js";

/**
 * A toast: it arrives on its own, and it leaves on its own.
 *
 * The entrance is declared in the markup (`data-enter="rise"` in
 * _partials/_toast.html.twig) and played by motion.js, because a toast almost
 * always arrives in a turbo-stream — inserted into a document that painted
 * minutes ago, which is precisely the case CSS alone cannot see. The exit is
 * the one this controller drives: nobody asked for a toast to go, so one that
 * simply is not there any more reads as a glitch rather than as a dismissal.
 *
 * ## The time left is a ring, and the ring is not the clock
 *
 * The ring around the icon empties while the toast stays. It is only drawn
 * from the deadline kept here; the timer is what ends the toast. An animation
 * that ended it would be simpler, but a browser does not run animations in a
 * tab nobody is looking at: press Send, change tabs, come back, and "Sending…"
 * would still be offering an Undo for a mail that had left.
 *
 * ## Pausing is for toasts that only have to be read
 *
 * With `pausable`, the clock stands still while the pointer or the keyboard
 * focus is on the toast. It stops THIS clock and no other. Where the time is a
 * promise the server keeps — the cancel window of a send — the toast must not
 * be pausable, or a hovering reader is shown an Undo that has already expired.
 * _toast.html.twig decides which is which.
 *
 * Values:
 *   duration  — ms on screen; 0 stays until it is closed
 *   pausable  — whether hovering or focusing it stops the clock
 *
 * Targets:
 *   left      — the part of the ring that empties; absent when duration is 0
 */
export default class extends Controller {
    static values = {
        duration: { type: Number, default: 4000 },
        pausable: { type: Boolean, default: false },
    };

    static targets = ["left"];

    connect() {
        // 0: stays until it is closed, for a warning that asks for something.
        if (this.durationValue <= 0) {
            return;
        }

        this.remaining = this.durationValue;
        this.hovered   = false;
        this.focused   = false;

        this.#drawRing();
        this.#run();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.ring?.cancel();
    }

    /**
     * Only a pointer that moves is reading. A toast can appear underneath one
     * that is resting where the reader last clicked, and that must not hold it.
     */
    read(event) {
        if (0 === event.movementX && 0 === event.movementY) {
            return;
        }

        this.hovered = true;
        this.#settle();
    }

    unread() {
        this.hovered = false;
        this.#settle();
    }

    /** Keyboard focus only: a click on the copy button leaves focus behind, and would hold the toast for good. */
    focus(event) {
        this.focused = event.target.matches(":focus-visible");
        this.#settle();
    }

    blur() {
        this.focused = false;
        this.#settle();
    }

    /** Back in a tab whose timers and animations were throttled: go by the deadline. */
    resync() {
        if (false === document.hidden && undefined !== this.endsAt) {
            this.#hold();
            this.#settle();
        }
    }

    dismiss() {
        clearTimeout(this.timer);
        this.ring?.pause();

        // leave() removes the node itself once the animation is done, and in
        // the same tick when motion is off.
        leave(this.element);
    }

    // ── Private ───────────────────────────────────────────────────────────

    /** Run or hold, whichever the pointer and the focus now ask for. */
    #settle() {
        if (this.durationValue <= 0) {
            return;
        }

        const held = this.pausableValue && (this.hovered || this.focused);

        if (held && undefined !== this.endsAt) {
            this.#hold();
        } else if (false === held && undefined === this.endsAt) {
            this.#run();
        }
    }

    #run() {
        this.endsAt = Date.now() + this.remaining;
        this.timer  = setTimeout(() => this.dismiss(), this.remaining);

        if (this.ring) {
            this.ring.currentTime = this.durationValue - this.remaining;
            this.ring.play();
        }
    }

    #hold() {
        clearTimeout(this.timer);

        this.remaining = Math.max(0, this.endsAt - Date.now());
        this.endsAt    = undefined;
        this.ring?.pause();
    }

    /**
     * Without motion the ring goes down a notch a second instead of sweeping:
     * how long an Undo is still good for is information, not decoration.
     */
    #drawRing() {
        if (false === this.hasLeftTarget) {
            return;
        }

        const seconds = Math.max(1, Math.round(this.durationValue / 1000));

        this.ring = this.leftTarget.animate(
            { strokeDashoffset: ["0", "100"] },
            {
                duration: this.durationValue,
                easing:   motionIsOff() ? `steps(${seconds})` : "linear",
                fill:     "forwards",
            },
        );
    }
}
