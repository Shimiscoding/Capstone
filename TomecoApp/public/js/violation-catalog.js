(() => {
    const modal = document.getElementById('editCatalogModal');
    const form = document.getElementById('editCatalogForm');
    if (!modal || !form) return;

    const title = document.getElementById('editCatalogTitle');
    const context = document.getElementById('editCatalogContext');
    const method = document.getElementById('catalogMethod');
    const sectionField = document.getElementById('catalogSectionField');
    const sectionNumber = document.getElementById('catalogSection');
    const labelField = document.getElementById('catalogLabelField');
    const categoryLabel = document.getElementById('catalogLabel');
    const categoryField = document.getElementById('catalogCategoryField');
    const category = document.getElementById('catalogCategory');
    const descriptionField = document.getElementById('catalogDescriptionField');
    const description = document.getElementById('catalogDescription');
    const fines = document.getElementById('catalogFines');
    const submit = form.querySelector('button[type="submit"]');
    const buttons = Array.from(document.querySelectorAll('[data-catalog-entry]'));
    const fields = [sectionNumber, categoryLabel, category, description, fines];
    let opener = null;

    function readPayload(value) {
        try {
            const entry = JSON.parse(value);
            return entry && ['sections', 'categories'].includes(entry.kind) && ['create', 'edit'].includes(entry.mode)
                && typeof entry.url === 'string' ? entry : null;
        } catch (error) {
            return null;
        }
    }

    function clearFieldError(field) {
        field.removeAttribute('aria-invalid');
        field.setAttribute('aria-describedby', `${field.id}Help`);
        document.getElementById(`${field.id}Error`).hidden = true;
    }

    function resetBusyState() {
        delete form.dataset.submitting;
        form.removeAttribute('aria-busy');
        submit.disabled = false;
    }

    function openEditor(entry, trigger, preserveErrors = false) {
        if (!entry) return;
        opener = trigger;
        resetBusyState();
        if (!preserveErrors) fields.forEach(clearFieldError);

        const isSection = entry.kind === 'sections';
        const isCreate = entry.mode === 'create';
        const dialogName = `${isCreate ? 'Add' : 'Edit'} violation ${isSection ? 'section' : 'category'}`;
        title.textContent = dialogName;
        context.textContent = isCreate ? `Create a new violation ${isSection ? 'section' : 'category'}.`
            : (isSection ? `Section ${entry.section}` : entry.category);
        form.action = entry.url;
        method.disabled = isCreate;
        submit.textContent = isCreate ? `Add ${isSection ? 'section' : 'category'}` : 'Save changes';
        sectionField.hidden = !isSection || !isCreate;
        sectionNumber.disabled = !isSection || !isCreate;
        sectionNumber.required = isSection && isCreate;
        sectionNumber.value = isSection && isCreate ? String(entry.section ?? '') : '';
        labelField.hidden = isSection;
        categoryLabel.disabled = isSection;
        categoryLabel.required = !isSection;
        categoryLabel.value = isSection ? '' : String(entry.label ?? '');
        categoryField.hidden = !isSection;
        category.disabled = !isSection;
        category.required = isSection;
        const categoryValue = isSection ? String(entry.categoryId ?? '') : '';
        category.value = categoryValue;
        if (category.value !== categoryValue) category.value = '';
        descriptionField.hidden = !isSection;
        description.disabled = !isSection;
        description.required = isSection;
        description.value = isSection ? String(entry.description ?? '') : '';
        fines.value = entry.fines == null ? '' : String(entry.fines);
        modal.querySelectorAll('[data-close-catalog-modal]').forEach(button => {
            button.setAttribute('aria-label', `${button.closest('.attendance-modal-head') ? 'Close' : 'Cancel'} ${dialogName} dialog`);
        });

        modal.showModal();
        const firstField = isSection ? (isCreate ? sectionNumber : category) : categoryLabel;
        (form.querySelector('[aria-invalid="true"]:not(:disabled)') ?? firstField).focus();
    }

    buttons.forEach(button => {
        button.addEventListener('click', () => openEditor(readPayload(button.dataset.catalogEntry), button));
    });
    modal.querySelectorAll('[data-close-catalog-modal]').forEach(button => {
        button.addEventListener('click', () => modal.close());
    });
    modal.addEventListener('close', () => {
        resetBusyState();
        (opener?.isConnected ? opener : document.getElementById('catalogSearch'))?.focus();
    });
    fields.forEach(field => {
        ['input', 'change'].forEach(eventName => field.addEventListener(eventName, () => clearFieldError(field)));
    });
    form.addEventListener('submit', event => {
        if (form.dataset.submitting === 'true' || !form.getAttribute('action')) {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        form.setAttribute('aria-busy', 'true');
        submit.disabled = true;
    });
    window.addEventListener('pageshow', resetBusyState);

    const retryEntry = readPayload(modal.dataset.retryEntry);
    if (retryEntry) {
        const retryButton = buttons.find(button => {
            const entry = readPayload(button.dataset.catalogEntry);
            return entry?.kind === retryEntry.kind && entry.mode === retryEntry.mode
                && (entry.mode === 'create' || String(entry.id) === String(retryEntry.id));
        });
        openEditor(retryEntry, retryButton ?? null, true);
    }
})();
