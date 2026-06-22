/* Drinko Crawler — Admin JS v1.5.0 */
var DrinkoCrawler = window.DrinkoCrawler || window.DC || {};

jQuery( function ( $ ) {

    var lojasCats = {};
    var running   = false;

    $( '#dc-loja' ).on( 'change', function () {
        carregaCats( $( this ).val() );
    } ).trigger( 'change' );

    function carregaCats( loja ) {
        $( '#dc-categoria' ).empty().append( '<option value="all">Todas</option>' );
        var cats = lojasCats[ loja ];
        if ( cats ) {
            $.each( cats, function ( _, c ) {
                $( '#dc-categoria' ).append( '<option value="' + c + '">' + c + '</option>' );
            } );
        }
    }

    $.post( DrinkoCrawler.ajax_url, {
        action: 'drinko_get_cats',
        nonce:  DrinkoCrawler.nonce,
    }, function ( res ) {
        if ( res.success ) {
            lojasCats = res.data.cats || {};
            $( '#dc-loja' ).trigger( 'change' );
        }
    } );

    // ── Crawl ─────────────────────────────────────────────────────────────────

    $( '#dc-run' ).on( 'click', function () {
        if ( running ) return;
        running = true;

        var loja    = $( '#dc-loja'      ).val();
        var cat     = $( '#dc-categoria' ).val();
        var paginas = $( '#dc-paginas'   ).val();
        var url     = $( '#dc-url'       ).val().trim();

        $( '#dc-run'      ).hide();
        $( '#dc-stop'     ).show();
        $( '#dc-progress' ).show();
        $( '#dc-log'      ).addClass( 'active' ).text( '' );
        setBar( 5 );
        setStatus( 'Conectando com a loja...' );

        $.post( DrinkoCrawler.ajax_url, {
            action: 'drinko_run_crawl', nonce: DrinkoCrawler.nonce,
            loja: loja, categoria: cat, paginas: paginas, url: url,
        }, function ( res ) {
            setBar( 100 );
            running = false;
            $( '#dc-run' ).show();
            $( '#dc-stop' ).hide();
            if ( res.success ) {
                var d = res.data;
                setStatus( 'Concluido: ' + ( d.novos || 0 ) + ' novos, ' + ( d.precos || 0 ) + ' preco mudou, ' + ( d.ignorados || 0 ) + ' existentes, ' + ( d.erros || 0 ) + ' erros.' );
                if ( d.log && d.log.length ) $( '#dc-log' ).text( d.log.join( '\n' ) );
                setTimeout( function () { location.reload(); }, 2000 );
            } else {
                setStatus( 'Erro: ' + ( res.data && res.data.msg ? res.data.msg : 'desconhecido' ) );
            }
        } ).fail( function ( xhr ) {
            running = false;
            $( '#dc-run' ).show();
            $( '#dc-stop' ).hide();
            setStatus( 'Erro de conexao. Status: ' + xhr.status );
        } );

        var pct = 5, timer = setInterval( function () {
            if ( ! running ) { clearInterval( timer ); return; }
            pct = Math.min( pct + 3, 90 );
            setBar( pct );
        }, 1500 );
    } );

    $( '#dc-stop' ).on( 'click', function () {
        running = false;
        $( '#dc-run' ).show();
        $( '#dc-stop' ).hide();
        $( '#dc-progress' ).hide();
        setStatus( 'Parado pelo usuario.' );
    } );

    // ── Limpar ────────────────────────────────────────────────────────────────

    $( '#dc-clear' ).on( 'click', function () {
        if ( ! confirm( 'Limpar resultados ignorados e importados?' ) ) return;
        $.post( DrinkoCrawler.ajax_url, { action: 'drinko_clear_results', nonce: DrinkoCrawler.nonce }, function ( res ) {
            if ( res.success ) location.reload();
        } );
    } );

    // ── Importar ──────────────────────────────────────────────────────────────

    $( document ).on( 'click', '.dc-import', function () {
        var btn = $( this ), id = btn.data( 'id' );
        btn.text( 'Importando...' ).prop( 'disabled', true );
        $.post( DrinkoCrawler.ajax_url, { action: 'drinko_import_row', nonce: DrinkoCrawler.nonce, id: id }, function ( res ) {
            if ( res.ok || res.success ) {
                btn.closest( 'tr' ).find( '.dc-badge' ).text( 'importado' ).removeClass().addClass( 'dc-badge dc-badge-importado' );
                btn.text( 'Importado' );
                if ( res.data && res.data.edit_url ) {
                    btn.after( ' <a href="' + res.data.edit_url + '" target="_blank" class="button button-small">Editar</a>' );
                }
            } else {
                btn.text( 'Erro' ).prop( 'disabled', false );
                alert( 'Erro ao importar: ' + ( ( res.data && res.data.msg ) || 'desconhecido' ) );
            }
        } );
    } );

    // ── Atualizar preco ───────────────────────────────────────────────────────

    $( document ).on( 'click', '.dc-update-price', function () {
        var btn = $( this ), id = btn.data( 'id' );
        btn.text( 'Atualizando...' ).prop( 'disabled', true );
        $.post( DrinkoCrawler.ajax_url, { action: 'drinko_update_price', nonce: DrinkoCrawler.nonce, id: id }, function ( res ) {
            if ( res.ok || res.success ) {
                btn.closest( 'tr' ).find( '.dc-badge' ).text( 'preco_atualizado' ).removeClass().addClass( 'dc-badge dc-badge-preco_atualizado' );
                btn.text( 'Atualizado' );
            } else {
                btn.text( 'Erro' ).prop( 'disabled', false );
                alert( 'Erro: ' + ( ( res.data && res.data.msg ) || 'desconhecido' ) );
            }
        } );
    } );

    // ── Dispensar (marca ignorado, nao apaga) ─────────────────────────────────

    $( document ).on( 'click', '.dc-dismiss', function () {
        var btn = $( this ), id = btn.data( 'id' );
        btn.text( '...' ).prop( 'disabled', true );
        $.post( DrinkoCrawler.ajax_url, { action: 'drinko_dismiss_row', nonce: DrinkoCrawler.nonce, id: id }, function ( res ) {
            if ( res.success ) btn.closest( 'tr' ).fadeOut( 300, function () { $( this ).remove(); } );
        } );
    } );

    // ── Deletar (apaga da tabela definitivamente) ─────────────────────────────

    $( document ).on( 'click', '.dc-delete', function () {
        var btn = $( this ), id = btn.data( 'id' );
        if ( ! confirm( 'Apagar este item da lista permanentemente?' ) ) return;
        btn.text( '...' ).prop( 'disabled', true );
        $.post( DrinkoCrawler.ajax_url, { action: 'drinko_delete_row', nonce: DrinkoCrawler.nonce, id: id }, function ( res ) {
            if ( res.success ) btn.closest( 'tr' ).fadeOut( 300, function () { $( this ).remove(); } );
        } );
    } );

    // ── Checkbox: select-all e controle da bulk bar ──────────────────────────

    function atualizaBulkBar() {
        var checked = $( '.dc-check-row:checked' );
        var n = checked.length;
        if ( n > 0 ) {
            $( '#dc-bulk-bar' ).css( 'display', 'flex' );
            $( '#dc-bulk-count' ).text( n + ' selecionado' + ( n > 1 ? 's' : '' ) );
        } else {
            $( '#dc-bulk-bar' ).hide();
        }
        $( '#dc-bulk-status' ).text( '' );
    }

    $( document ).on( 'change', '#dc-check-all', function () {
        $( '.dc-check-row' ).prop( 'checked', $( this ).is( ':checked' ) );
        atualizaBulkBar();
    } );

    $( document ).on( 'change', '.dc-check-row', function () {
        var total   = $( '.dc-check-row' ).length;
        var checked = $( '.dc-check-row:checked' ).length;
        $( '#dc-check-all' ).prop( 'indeterminate', checked > 0 && checked < total )
                            .prop( 'checked', checked === total );
        atualizaBulkBar();
    } );

    // ── Bulk Delete ───────────────────────────────────────────────────────────

    $( document ).on( 'click', '#dc-bulk-delete', function () {
        var ids = $( '.dc-check-row:checked' ).map( function () { return $( this ).val(); } ).get();
        if ( ! ids.length ) return;
        if ( ! confirm( 'Apagar ' + ids.length + ' item(s) permanentemente?' ) ) return;

        $( '#dc-bulk-delete' ).prop( 'disabled', true ).text( 'Apagando...' );
        $.post( DrinkoCrawler.ajax_url, {
            action: 'drinko_bulk_delete',
            nonce:  DrinkoCrawler.nonce,
            ids:    ids,
        }, function ( res ) {
            $( '#dc-bulk-delete' ).prop( 'disabled', false ).text( '🗑 Apagar selecionados' );
            if ( res.success ) {
                $( '.dc-check-row:checked' ).each( function () {
                    $( this ).closest( 'tr' ).fadeOut( 200, function () { $( this ).remove(); } );
                } );
                $( '#dc-check-all' ).prop( 'checked', false ).prop( 'indeterminate', false );
                $( '#dc-bulk-bar' ).hide();
            } else {
                alert( 'Erro ao apagar: ' + ( res.data || 'desconhecido' ) );
            }
        } );
    } );

    // ── Bulk Import (fila serial — um por vez para não sobrecarregar) ─────────

    $( document ).on( 'click', '#dc-bulk-import', function () {
        var ids = $( '.dc-check-row:checked' )
            .filter( function () {
                // Só importa linhas com status "novo"
                return $( this ).closest( 'tr' ).hasClass( 'status-novo' );
            } )
            .map( function () { return $( this ).val(); } ).get();

        if ( ! ids.length ) {
            alert( 'Nenhum item com status "novo" selecionado.' );
            return;
        }

        $( '#dc-bulk-import' ).prop( 'disabled', true );
        $( '#dc-bulk-delete' ).prop( 'disabled', true );

        var done = 0, erros = 0;

        function importNext() {
            if ( ! ids.length ) {
                $( '#dc-bulk-import' ).prop( 'disabled', false );
                $( '#dc-bulk-delete' ).prop( 'disabled', false );
                $( '#dc-bulk-status' ).text( 'Concluído: ' + done + ' importados, ' + erros + ' erros.' );
                $( '#dc-check-all' ).prop( 'checked', false ).prop( 'indeterminate', false );
                return;
            }
            var id = ids.shift();
            var row = $( '.dc-check-row[value="' + id + '"]' ).closest( 'tr' );
            $( '#dc-bulk-status' ).text( 'Importando ' + ( done + erros + 1 ) + '...' );

            $.post( DrinkoCrawler.ajax_url, {
                action: 'drinko_bulk_import',
                nonce:  DrinkoCrawler.nonce,
                id:     id,
            }, function ( res ) {
                if ( res.success || res.ok ) {
                    done++;
                    row.find( '.dc-badge' ).text( 'importado' ).removeClass().addClass( 'dc-badge dc-badge-importado' );
                    row.removeClass( 'status-novo' ).addClass( 'status-importado' );
                    row.find( '.dc-import' ).text( 'Importado' ).prop( 'disabled', true );
                    if ( res.data && res.data.edit_url ) {
                        row.find( '.dc-import' ).after( ' <a href="' + res.data.edit_url + '" target="_blank" class="button button-small">Editar</a>' );
                    }
                } else {
                    erros++;
                    row.find( '.dc-badge' ).text( 'erro' ).removeClass().addClass( 'dc-badge' ).css( 'background', '#b32d2e' );
                }
                importNext();
            } ).fail( function () {
                erros++;
                importNext();
            } );
        }

        importNext();
    } );

    // ── Helpers ───────────────────────────────────────────────────────────────

    function setBar( pct ) { $( '#dc-bar' ).css( 'width', pct + '%' ); }
    function setStatus( msg ) { $( '#dc-status' ).text( msg ); }

} );
