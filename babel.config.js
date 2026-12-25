module.exports = (api) => {
    const isTest = api.env('test');

    return {
        presets: [
            // Tests run in the current Node; shipped code is fully transpiled for older browsers.
            ['@babel/preset-env', isTest ? { targets: { node: 'current' } } : { forceAllTransforms: true }],
            // Bundles must use the React global WordPress provides. The automatic
            // runtime would bundle react/jsx-runtime, tying them to one React version.
            ['@babel/preset-react', { runtime: isTest ? 'automatic' : 'classic' }]
        ]
    };
};
