/*
 * The «TruSend question line» block in the editor (CHA-1900). The site gets
 * the `[trusend_ask]` tag from trusend.php; the widget does not run in the
 * editor, so here the line is a stand-in with the block's two settings.
 */
(({ blocks, blockEditor, components, element, i18n }) => {
  const h = element.createElement;
  const { __ } = i18n;

  blocks.registerBlockType('trusend/ask', {
    apiVersion: 3,
    title: __('TruSend question line', 'trusend'),
    description: __(
      'A field where visitors ask a question; the conversation opens right under it.',
      'trusend',
    ),
    category: 'widgets',
    icon: 'format-chat',
    keywords: ['chat', 'ask', 'nerv'],
    attributes: {
      placeholder: { type: 'string', default: '' },
      maxWidth: { type: 'number', default: 560 },
    },
    supports: { html: false },
    edit: ({ attributes, setAttributes }) => {
      const blockProps = blockEditor.useBlockProps();
      return h(
        element.Fragment,
        null,
        h(
          blockEditor.InspectorControls,
          null,
          h(
            components.PanelBody,
            { title: __('Question line', 'trusend') },
            h(components.TextControl, {
              label: __('Placeholder', 'trusend'),
              help: __(
                'Empty: the text set in TruSend, else a default in the visitor’s language.',
                'trusend',
              ),
              value: attributes.placeholder,
              onChange: (placeholder) => setAttributes({ placeholder }),
            }),
            h(components.RangeControl, {
              label: __('Maximum width, px', 'trusend'),
              min: 280,
              max: 960,
              step: 20,
              value: attributes.maxWidth,
              onChange: (maxWidth) => setAttributes({ maxWidth }),
            }),
          ),
        ),
        h(
          'div',
          blockProps,
          h(
            'div',
            {
              style: {
                maxWidth: `${attributes.maxWidth}px`,
                height: '48px',
                boxSizing: 'border-box',
                display: 'flex',
                alignItems: 'center',
                padding: '0 18px',
                border: '1px solid #d4d4d8',
                borderRadius: '9999px',
                color: '#71717a',
              },
            },
            attributes.placeholder || __('Ask a question', 'trusend'),
          ),
        ),
      );
    },
    // Rendered on the site by trusend.php.
    save: () => null,
  });
})(window.wp);
