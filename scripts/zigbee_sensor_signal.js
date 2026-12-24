// scripts/zigbee_sensor_signal.js - A Zigbee2MQTT external extension (it runs inside Zigbee2MQTT, which keeps its copy in
// /opt/zigbee2mqtt/data/external_extensions): how well a battery sensor is heard by the device it's connected through.
// The link quality Zigbee2MQTT gives with a sensor's readings is only the last hop, from the last relay to the dongle;
// the sensor's own signal is in the neighbor table of its parent (a plug, or the dongle). Every minute each sensor's
// parent, and only it, is asked for that table (a few small packets), and the answer goes to
// zigbee2mqtt/homeio/sensor-signal, for scripts/zigbee_monitor.php:
//   {"sensors": {"<sensor ieee>": {"via": "<parent ieee>", "lqi": 0-255}}}
// A sensor whose parent isn't known, or no longer lists it, is looked for among the routers heard from lately, at most
// every SEARCH_MS. Install or update it, without a restart: sudo php scripts/zigbee_extension.php
const EVERY_MS = 60 * 1000;
const SEARCH_MS = 10 * 60 * 1000;
const AWAKE_MS = 5 * 60 * 1000;  // a router not heard from in this long isn't asked (each ask of a dead one waits out)
const CHILD = 1;                 // neighbor table: this neighbor is the device's own child

class HomeioSensorSignal {
    constructor(zigbee, mqtt, state, publishEntityState, eventBus, enableDisableExtension, restartCallback, addExtension, settings, logger) {
        this.zigbee = zigbee;
        this.mqtt = mqtt;
        this.logger = logger;
        this.parents = new Map();   // sensor ieee -> parent ieee
        this.searched = 0;
        this.busy = false;
    }

    async start() {
        this.timer = setInterval(() => this.run(), EVERY_MS);
        setTimeout(() => this.run(), 3000);
    }

    async stop() {
        clearInterval(this.timer);
        this.stopped = true;
    }

    // The neighbors a device hears: ieee -> {lqi, child}; null if it doesn't answer
    async neighbors(device) {
        try {
            const table = await device.zh.lqi();
            return new Map(table.map((n) => [n.eui64, {lqi: n.lqi, child: n.relationship === CHILD}]));
        } catch (error) {
            this.logger.debug(`HomeIO sensor signal: ${device.name} didn't answer (${error.message})`);
            return null;
        }
    }

    async run() {
        if (this.busy || this.stopped) return;
        this.busy = true;
        try {
            const all = [...this.zigbee.devicesIterator()];
            const sensors = all.filter((d) => d.zh.type === 'EndDevice' && !d.options.disabled).map((d) => d.ieeeAddr);
            if (!sensors.length) return;
            const found = {};
            const note = (ieee, parent, heard) => {
                this.parents.set(ieee, parent.ieeeAddr);
                found[ieee] = {via: parent.ieeeAddr, lqi: heard.lqi};
            };
            const known = new Set(this.parents.values());
            for (const parent of all.filter((d) => known.has(d.ieeeAddr))) {
                const heard = await this.neighbors(parent);
                for (const ieee of sensors) {
                    if (!heard || this.parents.get(ieee) !== parent.ieeeAddr) continue;
                    if (heard.has(ieee)) note(ieee, parent, heard.get(ieee));
                    else this.parents.delete(ieee);  // it has moved to another
                }
            }
            const lost = sensors.filter((ieee) => !found[ieee]);  // unknown, moved, or its parent isn't answering
            if (lost.length && Date.now() - this.searched > SEARCH_MS) {
                this.searched = Date.now();
                const others = {};  // heard, but not as a child: the best of them if nobody has it as one
                for (const router of all) {
                    const coordinator = router.zh.type === 'Coordinator';
                    if (!coordinator && (router.zh.type !== 'Router' || Date.now() - (router.zh.lastSeen ?? 0) > AWAKE_MS)) continue;
                    const heard = await this.neighbors(router);
                    for (const ieee of lost) {
                        const n = heard?.get(ieee);
                        if (n?.child && !found[ieee]) note(ieee, router, n);
                        else if (n && n.lqi > (others[ieee]?.n.lqi ?? 0)) others[ieee] = {router, n};
                    }
                }
                for (const ieee of lost) if (!found[ieee] && others[ieee]) note(ieee, others[ieee].router, others[ieee].n);
            }
            if (Object.keys(found).length) await this.mqtt.publish('homeio/sensor-signal', JSON.stringify({sensors: found}), {skipLog: true});
        } catch (error) {
            this.logger.error(`HomeIO sensor signal: ${error.message}`);
        } finally {
            this.busy = false;
        }
    }
}

module.exports = HomeioSensorSignal;
