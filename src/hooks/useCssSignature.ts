import apiFetch from '@wordpress/api-fetch';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { select, useDispatch } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useRef } from '@wordpress/element';
import type { MutableRefObject } from 'react';

// Keyed by block, not component, so a block that remounts mid-request still gets its signature.
const pending = new Map<
	string,
	{ timer: ReturnType<typeof setTimeout>; token: number; key: string }
>();
let lastToken = 0;

const text = (value: unknown) => (typeof value === 'string' ? value : '');

export const useCssSignature = ({
	attributes,
	setAttributes,
	clientId,
	compiled,
	compiledFrom,
	editedInPanel,
}: {
	attributes: Record<string, unknown>;
	setAttributes: (attrs: Record<string, unknown>) => void;
	clientId: string;
	compiled: string;
	compiledFrom: string;
	editedInPanel: MutableRefObject<boolean>;
}) => {
	const classId = text(attributes.pcssClassId);
	const css = text(attributes.pcssAdditionalCss);
	const savedCompiled = text(attributes.pcssAdditionalCssCompiled);
	const signature = text(attributes.pcssSignature);
	const lastSigned = useRef(
		signature ? JSON.stringify([classId, css, savedCompiled]) : '',
	);
	const { lockPostSaving, unlockPostSaving } = useDispatch(editorStore);

	useEffect(() => {
		if (!classId || !compiled) return;
		// A stored compile can hold CSS the panel never shows, so only the panel's own compile is signed.
		if (compiledFrom !== JSON.stringify([classId, css])) return;
		const key = JSON.stringify([classId, css, compiled]);
		if (pending.get(clientId)?.key === key) return;
		const edited = editedInPanel.current;
		if (edited && key === lastSigned.current) return;
		// A recompile on load must not approve CSS saved by someone without edit_css.
		if (!edited && (compiled === savedCompiled || !signature)) return;

		const lock = `pattern-css-${clientId}`;
		const previous = edited ? null : { compiled: savedCompiled, signature };
		const token = ++lastToken;
		clearTimeout(pending.get(clientId)?.timer);
		lockPostSaving(lock);
		const timer = setTimeout(() => {
			apiFetch<{ signature: string }>({
				path: '/pattern-css/v1/sign',
				method: 'POST',
				data: { classId, css, compiled, previous },
			})
				.then((response) => {
					if (pending.get(clientId)?.token !== token) return;
					const now =
						select(blockEditorStore).getBlockAttributes(clientId);
					if (now?.pcssClassId !== classId) return;
					if (now?.pcssAdditionalCss !== css) return;
					lastSigned.current = key;
					setAttributes({
						pcssAdditionalCssCompiled: compiled,
						pcssSignature: response.signature,
					});
				})
				.catch(() => undefined)
				.finally(() => {
					if (pending.get(clientId)?.token !== token) return;
					pending.delete(clientId);
					unlockPostSaving(lock);
				});
		}, 300);
		pending.set(clientId, { timer, token, key });
	}, [
		classId,
		css,
		compiled,
		compiledFrom,
		savedCompiled,
		signature,
		clientId,
		editedInPanel,
		setAttributes,
		lockPostSaving,
		unlockPostSaving,
	]);
};
