import { standardLists } from '@/lib/quillLists';
import Quill from 'quill';
import 'quill/dist/quill.snow.css';
import { useEffect, useRef } from 'react';

const toolbar = [
    [{ header: [1, 2, 3, false] }],
    ['bold', 'italic', 'underline', 'strike', 'blockquote'],
    [{ color: [] }, { background: [] }],
    [{ list: 'ordered' }, { list: 'bullet' }],
    ['link', 'image'],
    ['clean'],
];

const formats = ['header', 'bold', 'italic', 'underline', 'strike', 'blockquote', 'color', 'background', 'list', 'link', 'image'];

function CustomReactQuill({ value, onChange, additionalStyles = '' }) {
    const wrapperRef = useRef<HTMLDivElement>(null);
    const quillRef = useRef<Quill | null>(null);
    const currentHtml = useRef<string | null>(null);
    const onChangeRef = useRef(onChange);
    onChangeRef.current = onChange;

    useEffect(() => {
        const wrapper = wrapperRef.current;
        const quill = new Quill(wrapper.appendChild(document.createElement('div')), {
            theme: 'snow',
            modules: { toolbar },
            formats,
        });

        quill.on('text-change', () => {
            currentHtml.current = standardLists(quill.root.innerHTML);
            onChangeRef.current(currentHtml.current);
        });
        quillRef.current = quill;

        return () => {
            quillRef.current = null;
            currentHtml.current = null;
            wrapper.replaceChildren();
        };
    }, []);

    // Carga el texto inicial y los cambios que vienen de afuera, no los que escribe el propio editor.
    useEffect(() => {
        const html = value ?? '';

        if (html !== currentHtml.current) {
            currentHtml.current = html;
            quillRef.current.setContents(quillRef.current.clipboard.convert({ html }), 'silent');
        }
    }, [value]);

    return (
        <div className="quill-wrapper">
            <div ref={wrapperRef} className={`bg-white ${additionalStyles}`} />
            <style>{`
                .quill-wrapper .ql-container,
                .quill-wrapper .ql-toolbar {
                    background-color: white;
                }

                .quill-wrapper .ql-editor {
                    background-color: white;
                    min-height: 200px;
                }
            `}</style>
        </div>
    );
}

export default CustomReactQuill;
