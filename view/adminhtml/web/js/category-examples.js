define([], function () {
  'use strict';
  return function setupCategoryExamples(form, choice, preparePreviewContent) {
    const store = form.elements.store_id;
    const category = form.elements.category_id;
    const status = form.querySelector('[role=status]');
    const fields = form.querySelector('[data-category-values]');
    const frame = form.querySelector('iframe');
    const link = form.querySelector('[data-category-link]');
    let generation = 0;

    async function request(detail) {
      const current = ++generation;
      fields.replaceChildren();
      frame.hidden = link.hidden = true;
      frame.removeAttribute('src');
      link.removeAttribute('href');
      if (!detail) {
        category.replaceChildren(new Option('Choose a category…',''));
        category.disabled = true;
      } else if (!category.value) {
        status.textContent = 'Choose an example category.';
        return;
      }
      const data = new FormData(form);
      if (!detail) data.delete('category_id');
      status.textContent = detail ? 'Loading category…' : 'Searching categories…';
      try {
        const response = await fetch(form.dataset.categoryExamples,{method:'POST',body:data,headers:{'X-Requested-With':'XMLHttpRequest'}});
        if (!response.ok) throw Error('Could not load catalog categories. Check your access and try again.');
        const result = await response.json();
        if (current !== generation) return;
        if (!detail) {
          for (const item of result.categories) category.add(new Option(item.name,String(item.id)));
          category.disabled = !result.categories.length;
          status.textContent = result.more ? 'Showing the first 50 matches. Refine your search for more.' :
            category.disabled ? 'No matching categories in this store view.' : 'Choose an example category.';
          return;
        }
        for (const [key,label] of Object.entries({name:'Category name',description:'Description',meta_title:'SEO title',meta_description:'Meta description'})) {
          const term = document.createElement('dt');
          const value = document.createElement('dd');
          term.textContent = label;
          value.textContent = result.values[key] || 'Empty';
          fields.append(term,value);
        }
        status.textContent = result.landing_block_id ? 'This category also displays a shared CMS block.' : '';
        const option = store.selectedOptions[0];
        if (!result.request_path) { status.textContent += ' No storefront URL is available.'; return; }
        const base = new URL(option.dataset.base);
        const url = new URL(result.request_path,base);
        if (!['https:','http:'].includes(url.protocol) || url.origin !== base.origin) return;
        if ([...store.options].some(other=>other !== option && other.dataset.base === option.dataset.base)) url.searchParams.set('___store',option.dataset.code);
        link.href = url.href;
        link.hidden = false;
        if (url.origin === location.origin) {
          frame.src = url.href;
          frame.hidden = false;
        }
      } catch (error) { if (current === generation) status.textContent = error.message; }
    }
    frame.addEventListener('load',()=>{
      const doc = frame.contentDocument;
      if (!doc) return;
      preparePreviewContent(doc);
      doc.addEventListener('click',event=>{ if (event.target.closest('a,area')) event.preventDefault(); },true);
      doc.addEventListener('auxclick',event=>event.preventDefault(),true);
      doc.addEventListener('submit',event=>event.preventDefault(),true);
    });
    choice.addEventListener('click',()=>request(false),{once:true});
    form.addEventListener('submit',event=>{event.preventDefault(); request(false);});
    store.addEventListener('change',()=>request(false));
    category.addEventListener('change',()=>request(true));
  };
});
