/**
 * Catalog items in the hotel's own groups (Surf Session, Rental...) for a select; an item without a
 * group goes under its tax category's name.
 */
export function groupCatalogItems(items, t) {
    const groups = new Map();
    for (const item of items) {
        const label = item.group_name || t(`items.categories.${item.category}`);
        if (!groups.has(label)) groups.set(label, []);
        groups.get(label).push(item);
    }

    return [...groups.entries()].map(([label, list]) => ({ label, items: list }));
}
