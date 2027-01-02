#!/usr/bin/env node
/**
 * Copies a Vue Bits component into resources/js/components/bits, as its registry has it.
 *
 *   node scripts/add-vue-bit.mjs BlurText SoftAurora
 *
 * It writes source files only and installs nothing: the packages a component needs are printed,
 * and whoever adds it installs them and reads the file before using it. The classes of its template
 * are printed too: Tailwind is not run here, so take a component that brings its own <style>.
 */
import { mkdir, writeFile } from 'node:fs/promises';
import { dirname, join, normalize, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const REGISTRY = 'https://vue-bits.dev/r';
const target = join(dirname(fileURLToPath(import.meta.url)), '..', 'resources', 'js', 'components', 'bits');
const names = process.argv.slice(2);

if (names.length === 0 || names.some((name) => !/^[A-Za-z][A-Za-z0-9]*$/.test(name))) {
    console.error('Name the components, as on vue-bits.dev: node scripts/add-vue-bit.mjs BlurText');
    process.exit(1);
}

const needed = new Set();
const classes = new Set();

for (const name of names) {
    const answer = await fetch(`${REGISTRY}/${name}.json`);

    if (!answer.ok) {
        console.error(`${name}: the registry answered ${answer.status}.`);
        process.exitCode = 1;
        continue;
    }

    const item = await answer.json();

    for (const file of item.files || []) {
        const path = normalize(join(target, file.path));

        // A registry must not be able to write outside the folder of the bits.
        if (!path.startsWith(target + sep) || !/\.(vue|ts|js|css)$/.test(path)) {
            console.error(`${name}: left out ${file.path}.`);
            process.exitCode = 1;
            continue;
        }

        await mkdir(dirname(path), { recursive: true });
        await writeFile(path, file.content);
        console.log(`wrote ${file.path}`);

        const template = file.content.split('<script')[0];
        for (const [, list] of template.matchAll(/class="([^"]+)"/g)) {
            for (const [, words] of list.includes("'") ? list.matchAll(/'([^']*)'/g) : [[null, list]]) {
                words.split(/\s+/).filter(Boolean).forEach((word) => classes.add(word));
            }
        }
    }

    (item.dependencies || []).forEach((dependency) => needed.add(dependency));
    (item.registryDependencies || []).forEach((dependency) => console.log(`${name} also needs the bit ${dependency}`));
}

if (needed.size > 0) {
    console.log(`\nNeeds: ${[...needed].join(', ')}`);
}

if (classes.size > 0) {
    console.log(`\nClasses in the templates: ${[...classes].join(' ')}`);
}
