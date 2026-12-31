/** Quill 2 escribe toda lista como <ol data-list>; el sitio público necesita <ul>/<ol> normales. */
export function standardLists(html: string): string {
    return html.replace(/<ol>(.*?)<\/ol>/gs, (_list, items: string) => {
        let output = '';
        let open = '';

        for (const [, attributes, body] of items.matchAll(/<li([^>]*)>(.*?)<\/li>/gs)) {
            const tag = attributes.includes('data-list="ordered"') ? 'ol' : 'ul';

            if (tag !== open) {
                output += (open && `</${open}>`) + `<${tag}>`;
                open = tag;
            }

            output += `<li${attributes.replace(/ data-list="[^"]*"/, '')}>${body.replace(/<span class="ql-ui"[^>]*><\/span>/, '')}</li>`;
        }

        return `${output}</${open}>`;
    });
}
