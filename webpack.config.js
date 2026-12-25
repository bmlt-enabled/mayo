const path = require('path');

module.exports = {
    entry: {
        admin: './assets/js/src/admin.js',
        public: './assets/js/src/public.js'
    },
    output: {
        filename: '[name].bundle.js',
        path: path.resolve(__dirname, 'assets/js/dist')
    },
    module: {
        rules: [
            {
                test: /\.js$/,
                exclude: /node_modules/,
                use: 'babel-loader'
            }
        ]
    },
    externals: {
        'react': 'React',
        'react-dom': 'ReactDOM',
        '@wordpress/element': 'wp.element',
        '@wordpress/components': 'wp.components',
        '@wordpress/data': 'wp.data',
        '@wordpress/plugins': 'wp.plugins',
        '@wordpress/edit-post': 'wp.editPost',
        '@wordpress/editor': 'wp.editor',
        '@wordpress/i18n': 'wp.i18n'
    },
    resolve: {
        extensions: ['.js', '.jsx'],
    },
};
