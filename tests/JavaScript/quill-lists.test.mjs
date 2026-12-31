import assert from 'node:assert/strict';
import test from 'node:test';
import { standardLists } from '../../resources/js/lib/quillLists.ts';

const ui = '<span class="ql-ui" contenteditable="false"></span>';

test('separa viñetas y numeración en listas normales', () => {
    assert.equal(
        standardLists(
            `<p>a</p><ol><li data-list="bullet">${ui}<strong>x</strong></li><li data-list="bullet">${ui}y</li><li data-list="ordered" class="ql-align-center">${ui}z</li></ol>`,
        ),
        '<p>a</p><ul><li><strong>x</strong></li><li>y</li></ul><ol><li class="ql-align-center">z</li></ol>',
    );
});

test('no toca el contenido sin listas', () => {
    assert.equal(standardLists('<p>hola <br></p>'), '<p>hola <br></p>');
});
