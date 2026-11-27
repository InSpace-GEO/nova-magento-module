define([], function () {
  'use strict';
  return function setupCategoryExamples(form, choice, preparePreviewContent, contentMatches, setupViewport, markPreview, setupExampleFrame, setupFieldChoices) {
    const store = form.elements.store_id;
    const category = form.elements.category_id;
    const status = form.querySelector('[role=status]');
    const fields = form.querySelector('[data-category-values]');
    const frame = form.querySelector('iframe');
    const field = form.elements.field;
    const shell = form.closest('[data-nova-wizard]');
    const fieldChoices = setupFieldChoices(form);
    let values = {};
    let contentFields = {};
    let targets = new Map();
    let generation = 0;

    const previewStatus = form.querySelector('.nova-status');
    let states = {};
    let restore = () => {};
    const resizePreview = setupViewport(form,frame,highlight);
    const preview = setupExampleFrame(form,frame,previewStatus,resizePreview,bindPreview);
    function highlight() {
      fieldChoices.update(states);
      restore();
      restore = () => {};
      if (!preview.isReady()) return;
      previewStatus.textContent = '';
      if (shell.dataset.step !== '3') return;
      const inventory = new Map(Array.from(targets,([handle,node])=>[handle,[node]]));
      const matches = inventory.get(field.value);
      restore = markPreview(form,frame.contentDocument?.body,inventory,states,matches);
      if (matches) previewStatus.textContent = 'Highlighted ' + field.selectedOptions[0].textContent + '.';
      else if (field.value.startsWith('meta_')) previewStatus.textContent = 'SEO metadata is available in the field list.';
      else if (!frame.hidden) previewStatus.textContent = 'This field has no unique match in the category preview.';
    }
    form.addEventListener('nova-preview-states',event=>{ states = event.detail; highlight(); });
    field.addEventListener('change',highlight);
    form.addEventListener('nova-rules-open',highlight);
    form.addEventListener('nova-design-open',highlight);

    function updateOptions(inventory,labels = {}) {
      const selected = field.value;
      for (const option of [...field.options]) if (option.dataset.categoryElement) option.remove();
      contentFields = inventory;
      for (const [handle,item] of Object.entries(inventory)) {
        const option = new Option(item.code ? item.label : (item.templateLabel || labels[handle])+' - '+(item.href || item.text),handle);
        option.dataset.categoryElement = 'true';
        field.add(option);
      }
      if (Object.hasOwn(inventory,selected)) field.value = selected;
    }
    form.addEventListener('nova-content-fields',event=>{
      if (!event.detail) return;
      updateOptions(event.detail);
      fieldChoices.show([]);
      if (preview.isReady()) {
        refreshTargets(frame.contentDocument);
        highlight();
      }
    });

    async function request(detail, keepSelection = false) {
      const current = ++generation;
      const next = form.querySelector('[data-next]');
      const selected = keepSelection && !next.disabled ? category.selectedOptions[0] : null;
      if (!selected) {
        next.disabled = true;
        values = {};
        restore();
        states = {};
        targets.clear();
        fieldChoices.show([]);
        updateOptions({});
        fields.replaceChildren();
        preview.open(null);
      }
      if (!detail && !selected) {
        category.replaceChildren(new Option('Choose a category…',''));
        category.disabled = true;
      } else if (detail && !category.value) {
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
          category.replaceChildren(new Option('Choose a category…',''));
          for (const item of result.categories) category.add(new Option(item.name+' ('+(item.path || '#'+item.id)+')',String(item.id)));
          if (selected) {
            if (![...category.options].some(option=>option.value === selected.value)) category.add(selected);
            category.value = selected.value;
          }
          category.disabled = !selected && !result.categories.length;
          status.textContent = result.more ? 'Showing the first 50 matches. Refine your search for more.' :
            !result.categories.length ? 'No matching categories in this store view.' : 'Choose an example category.';
          return;
        }
        for (const [key,label] of Object.entries({name:'Category name',description:'Description',meta_title:'SEO title',meta_description:'Meta description'})) {
          const term = document.createElement('dt');
          const value = document.createElement('dd');
          term.textContent = label;
          value.textContent = result.values[key] || 'Empty';
          fields.append(term,value);
        }
        updateOptions({...result.attributes,...result.contentFields},result.labels);
        values = result.values;
        next.disabled = false;
        status.textContent = result.landing_block_id ? 'This category also displays a shared CMS block.' : '';
        const option = store.selectedOptions[0];
        if (!result.request_path) { status.textContent += ' No storefront URL is available.'; return; }
        const base = new URL(option.dataset.base);
        const url = new URL(result.request_path,base);
        if (!['https:','http:'].includes(url.protocol) || url.origin !== base.origin) return;
        if ([...store.options].some(other=>other !== option && other.dataset.base === option.dataset.base)) url.searchParams.set('___store',option.dataset.code);
        preview.open(url);
      } catch (error) { if (current === generation) status.textContent = error.message; }
    }
    function refreshTargets(doc) {
      const normalize = text => text.replace(/\s+/g,' ').trim();
      targets = new Map();
      const main = doc.querySelector('main, [role="main"]');
      if (main) {
        const markup = doc.createElement('template');
        markup.innerHTML = values.description || '';
        const description = markup.content.textContent;
        const productListing = '#product-list, .products-grid, .products-list, .product-item';
        for (const [handle,selector,expected] of [
          ['name','h1 .base, h1:not(:has(.base))',values.name],
          ['description','.category-description',description]
        ]) {
          if (!expected || !normalize(expected)) continue;
          const matches = [...main.querySelectorAll(selector)].filter(node=>!node.closest(productListing) && normalize(node.textContent) === normalize(expected));
          if (matches.length !== 1) continue;
          const node = matches[0];
          targets.set(handle,node);
        }
        const containers = [...main.querySelectorAll('.category-description')].filter(node=>!node.closest(productListing));
        const descriptionRegion = targets.get('description') || (containers.length === 1 ? containers[0] : null);
        const attributes = new Map();
        for (const [handle,item] of Object.entries(contentFields)) {
          if (!item.code || !item.text?.trim()) continue;
          const value = normalize(item.text);
          attributes.set(value,attributes.has(value) ? null : handle);
        }
        if (attributes.size) {
          const matches = new Map();
          for (const node of main.querySelectorAll('h1,h2,h3,h4,h5,h6,p,span,div,li,dt,dd')) {
            if (node.childElementCount || node.closest(productListing)) continue;
            const handle = attributes.get(normalize(node.textContent));
            if (handle) matches.set(handle,matches.has(handle) ? null : node);
          }
          for (const [handle,node] of matches) if (node) targets.set(handle,node);
        }
        if (descriptionRegion) {
          const index = new Map();
          for (const handle of Object.keys(contentFields)) {
            if (contentFields[handle].code) continue;
            const matches = contentMatches(descriptionRegion,'',contentFields,handle,index);
            if (matches.length === 1) targets.set(handle,matches[0]);
          }
        }
      }
      return main;
    }
    function bindPreview(doc) {
      previewStatus.textContent = '';
      preparePreviewContent(doc);
      const main = refreshTargets(doc);
      if (main) {
        main.addEventListener('click',event=>{
          if (shell.dataset.step !== '3') return;
          const handles = [];
          for (let node = event.target; node && node !== main; node = node.parentElement) {
            for (const [handle,target] of targets) {
              if (target === node && (handle !== 'description' || !handles.length)) handles.push(handle);
            }
          }
          fieldChoices.show(handles);
          if (!handles.length) {
            previewStatus.textContent = 'Choose a destination from the field list to map this part of the category.';
            return;
          }
          field.value = handles[(handles.indexOf(field.value)+1) % handles.length];
          field.dispatchEvent(new Event('change'));
        });
        highlight();
      }
      doc.addEventListener('click',event=>{ if (event.target.closest('a,area')) event.preventDefault(); },true);
      doc.addEventListener('auxclick',event=>event.preventDefault(),true);
      doc.addEventListener('submit',event=>event.preventDefault(),true);
    }
    choice.addEventListener('click',()=>request(false),{once:true});
    form.addEventListener('submit',event=>{event.preventDefault(); request(false,true);});
    store.addEventListener('change',()=>request(false));
    category.addEventListener('change',()=>request(true));
  };
});
