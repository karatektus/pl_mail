/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import { takeTransferKey } from "../../crypto/pairing.js";

/**
 * The last step of the browser sign-in for devices (#950): opens the
 * `plmail://pair` link that hands the app its pairing code.
 *
 * With keys, the transfer key goes into the link's fragment first. Only this
 * page holds it (crypto/pairing.js), between the form that sealed the keys
 * and this answer; without it — a reload — the link would hand the app keys
 * it cannot open, so the person is told to start again instead.
 */
export default class extends Controller {
    static targets = ["link", "lost"];

    static values = {
        uri: String,
        withKeys: Boolean,
    };

    connect() {
        let uri = this.uriValue;

        if (true === this.withKeysValue) {
            const key = takeTransferKey();

            if (null === key) {
                this.linkTarget.hidden = true;
                this.lostTarget.hidden = false;

                return;
            }

            uri = `${uri}#k=${key}`;
        }

        this.linkTarget.href = uri;
        window.location.assign(uri);
    }
}
