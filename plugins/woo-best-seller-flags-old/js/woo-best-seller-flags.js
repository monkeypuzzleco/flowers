// Run immediately when script loads, don't wait for document ready
(function($) {
    'use strict';
    
    // Check what type of page we're on
    const isShop = $('body').hasClass('woocommerce-shop');
    const isCategory = $('body').hasClass('tax-product_cat');
    const isArchive = $('body').hasClass('woocommerce-archive');
    
    console.log('WBSF: Script loaded - Shop:', isShop, 'Category:', isCategory, 'Archive:', isArchive);

    // Simple function to add ribbon
    function addRibbon($product, label) {
        if ($product.find('.custom-ribbon').length === 0) {
            const $ribbon = $('<span class="custom-ribbon">' + label + ' Best Seller</span>');
            $product.prepend($ribbon);
            console.log('WBSF: Added ribbon:', label, 'to element:', $product);
            console.log('WBSF: Product position CSS:', $product.css('position'));
            console.log('WBSF: Ribbon element:', $ribbon[0]);
            
            // Force position relative if not set
            if ($product.css('position') === 'static') {
                $product.css('position', 'relative');
                console.log('WBSF: Forced position relative on product container');
            }
        } else {
            console.log('WBSF: Ribbon already exists on product');
        }
    }

    // Run on shop pages, category pages, and product archives
    if (isShop || isCategory || isArchive) {
        console.log('WBSF: Running on product listing page');
        
        // Add loading indicator for better UX
        function addLoadingIndicator() {
            $('li.product, .product, .wc-block-product').each(function() {
                const $product = $(this);
                if ($product.find('.custom-ribbon').length === 0) {
                    $product.prepend('<span class="custom-ribbon loading" style="opacity: 0.3;">Loading...</span>');
                }
            });
        }
        
        // Remove loading indicators
        function removeLoadingIndicators() {
            $('.custom-ribbon.loading').remove();
        }
        
        // First, let's see what elements exist on the page
        console.log('WBSF: Analyzing page structure...');
        console.log('WBSF: Elements with "product" in class:', $('[class*="product"]').length);
        console.log('WBSF: Elements with "woocommerce" in class:', $('[class*="woocommerce"]').length);
        console.log('WBSF: Add to cart buttons:', $('.add_to_cart_button').length);
        console.log('WBSF: Elements with data-product_id:', $('[data-product_id]').length);
        
        // Log some actual class names to see what we're working with
        $('[class*="product"]').slice(0, 5).each(function(i) {
            console.log('WBSF: Sample element #' + i + ' classes:', this.className);
        });
        
        // Debug: Look for Divi-specific elements
        console.log('WBSF: Divi elements found:');
        console.log('WBSF: .et_pb_shop_grid_item:', $('.et_pb_shop_grid_item').length);
        console.log('WBSF: .et_shop_product:', $('.et_shop_product').length);
        console.log('WBSF: .et_pb_wc_cart_button:', $('.et_pb_wc_cart_button').length);
        console.log('WBSF: .et_pb_module:', $('.et_pb_module').length);
        console.log('WBSF: Elements with "et_pb" in class:', $('[class*="et_pb"]').length);
        
        // Debug: Show actual product-related elements
        $('[class*="et_pb"]').slice(0, 10).each(function(i) {
            const classes = $(this).attr('class') || '';
            if (classes.includes('product') || classes.includes('shop') || classes.includes('wc')) {
                console.log('WBSF: Divi element #' + i + ' classes:', classes);
            }
        });
        
        // Collect all product IDs first, then make ONE batch request
        const productData = [];
        
        // Method 1: Look for standard WooCommerce products (works with Divi)
        $('li.product, .product').each(function() {
            const $product = $(this);
            const classes = $product.attr('class') || '';
            
            // Try to extract product ID from classes like "post-10451"
            const classMatch = classes.match(/post-(\d+)/);
            const productId = classMatch ? classMatch[1] : null;
            
            if (productId && !productData.find(p => p.id === productId)) {
                productData.push({ id: productId, element: $product });
                console.log('WBSF: Found product ID:', productId);
            }
        });
        
        // Method 2: Look for WooCommerce block products (for other themes)
        $('.wc-block-product').each(function() {
            const $product = $(this);
            const classes = $product.attr('class') || '';
            
            // Try to extract product ID from classes like "post-123"
            const classMatch = classes.match(/post-(\d+)/);
            const productId = classMatch ? classMatch[1] : null;
            
            if (productId && !productData.find(p => p.id === productId)) {
                productData.push({ id: productId, element: $product });
                console.log('WBSF: Found WC block product ID:', productId);
            }
        });
        
        // Method 3: Look for traditional add to cart buttons (fallback)
        $('.add_to_cart_button').each(function() {
            const $addToCart = $(this);
            const productId = $addToCart.data('product_id');
            const $product = $addToCart.closest('[class*="product"], li, .item, .card, article');
            
            if (productId && $product.length && !productData.find(p => p.id === productId)) {
                productData.push({ id: productId, element: $product });
                console.log('WBSF: Found product via add-to-cart ID:', productId);
            }
        });
        
        console.log('WBSF: Total products found:', productData.length);
        
        // Make ONE batch AJAX request for all products
        if (productData.length > 0) {
            const productIds = productData.map(p => p.id);
            console.log('WBSF: Making batch request for products:', productIds);
            
            // Show loading indicators
            addLoadingIndicator();
            
            // Use timeout to ensure DOM is ready, but don't wait too long
            setTimeout(function() {
                $.post(wbsf_ajax.ajax_url, {
                    action: 'wbsf_check_best_sellers_batch',
                    product_ids: productIds,
                    nonce: wbsf_ajax.nonce
                })
                    .done(function(response) {
                        console.log('WBSF: Batch response:', response);
                        removeLoadingIndicators();
                        
                        if (response.success && response.data) {
                            // Process each product's best seller status
                            productData.forEach(function(product) {
                                const bestSellerData = response.data[product.id];
                                if (bestSellerData && bestSellerData.is_best_seller) {
                                    addRibbon(product.element, bestSellerData.label);
                                }
                            });
                        }
                    })
                    .fail(function(xhr, status, error) {
                        console.log('WBSF: Batch AJAX failed:', error);
                        removeLoadingIndicators();
                    });
            }, 100); // Small delay to ensure DOM is ready
        }
        
    } else {
        console.log('WBSF: Not a product listing page, skipping');
    }
});