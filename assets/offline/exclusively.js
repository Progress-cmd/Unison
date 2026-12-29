// Only one tab at a time does it; the others go without.
export default function exclusively(name, run)
{
    return navigator.locks
        ? navigator.locks.request(`unison.${name}`, { ifAvailable: true }, lock => lock ? run() : undefined)
        : run();
}
