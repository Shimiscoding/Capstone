(() => {
    const help = document.querySelector('[data-settings-help]');
    if (!help) return;

    const enhancement = help.querySelector('[data-help-enhancement]');
    const search = help.querySelector('[data-help-search]');
    const clear = help.querySelector('[data-help-clear]');
    const status = help.querySelector('[data-help-status]');
    const empty = help.querySelector('[data-help-empty]');
    const groups = [...help.querySelectorAll('[data-help-group]')];
    const articles = [...help.querySelectorAll('[data-help-article]')];
    if (!enhancement || !search || !clear || !status || !empty || !articles.length) return;

    const normalize = value => value.toLocaleLowerCase('en').replace(/\s+/g, ' ').trim();
    const index = articles.map(article => ({
        article,
        text: normalize([
            article.closest('[data-help-group]')?.dataset.helpCategory || '',
            article.dataset.helpKeywords || '',
            article.textContent,
        ].join(' ')),
    }));

    let composing = false;
    let filtering = false;
    let expansionBeforeSearch = new Map();

    const update = () => {
        const query = normalize(search.value);
        const words = query ? query.split(' ') : [];
        const hasQuery = words.length > 0;

        if (hasQuery && !filtering) {
            expansionBeforeSearch = new Map(articles.map(article => [article, article.open]));
        }

        let count = 0;
        index.forEach(({ article, text }) => {
            const matches = words.every(word => text.includes(word));
            article.hidden = !matches;
            if (matches) count += 1;
            if (hasQuery && matches) article.open = true;
            if (!hasQuery && filtering) article.open = expansionBeforeSearch.get(article) ?? false;
        });

        groups.forEach(group => {
            group.hidden = ![...group.querySelectorAll('[data-help-article]')].some(article => !article.hidden);
        });

        filtering = hasQuery;
        clear.hidden = search.value.length === 0;
        empty.hidden = count !== 0;
        status.textContent = hasQuery
            ? `${count} ${count === 1 ? 'guide found' : 'guides found'}.`
            : `${articles.length} guides available.`;
    };

    search.addEventListener('compositionstart', () => { composing = true; });
    search.addEventListener('compositionend', () => {
        composing = false;
        update();
    });
    search.addEventListener('input', event => {
        if (!composing && !event.isComposing) update();
    });
    search.addEventListener('search', () => {
        if (!composing) update();
    });
    clear.addEventListener('click', () => {
        composing = false;
        search.value = '';
        update();
        search.focus();
    });

    update();
    enhancement.hidden = false;
})();
