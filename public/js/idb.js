// Compatibility helpers backed by the shared, user/business-scoped database.
async function saveCategories(categories, parentId = null) {
    return offlineStore.put('categories', String(parentId || 'root'), categories);
}
async function getSubCategories(parentId) {
    const record = await offlineStore.get('categories', String(parentId || 'root'));
    return record ? record.data : [];
}
async function clearCategories() {
    return offlineStore.clear('categories');
}
