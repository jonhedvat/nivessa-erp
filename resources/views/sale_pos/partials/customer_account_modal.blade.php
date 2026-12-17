<!-- Customer Account Details Modal -->
<div class="modal fade" id="customer_account_modal" tabindex="-1" role="dialog" aria-labelledby="customerAccountModalLabel">
    <div class="modal-dialog modal-lg" role="document" style="max-width: 95%; margin: 10px auto;">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
                <h4 class="modal-title" id="customerAccountModalLabel">Customer Account Details</h4>
            </div>
            <div class="modal-body" style="overflow-x: hidden; overflow-y: auto; max-height: 70vh;">
                <div id="customer_account_loading" style="text-align: center; padding: 20px;">
                    <i class="fa fa-spinner fa-spin fa-2x"></i>
                    <p>Loading customer information...</p>
                </div>
                <div id="customer_account_content" style="display: none;">
                    <div class="row">
                        <div class="col-md-12">
                            <h4 id="modal_customer_name"></h4>
                        </div>
                    </div>
                    
                    <div class="row" style="margin-top: 20px;">
                        <div class="col-xs-12 col-md-6">
                            <div class="box box-primary">
                                <div class="box-header">
                                    <h3 class="box-title">Account Summary</h3>
                                </div>
                                <div class="box-body">
                                    <table class="table">
                                        <tr>
                                            <td><strong>Account Balance:</strong></td>
                                            <td class="text-danger" id="modal_account_balance">$0.00</td>
                                        </tr>
                                        <tr>
                                            <td><strong>Lifetime Purchases:</strong></td>
                                            <td id="modal_lifetime_purchases">$0.00</td>
                                        </tr>
                                        <tr>
                                            <td><strong>Loyalty Points:</strong></td>
                                            <td id="modal_loyalty_points">0</td>
                                        </tr>
                                        <tr>
                                            <td><strong>Loyalty Tier:</strong></td>
                                            <td id="modal_loyalty_tier">Bronze</td>
                                        </tr>
                                        <tr>
                                            <td><strong>Last Purchase:</strong></td>
                                            <td id="modal_last_purchase_date">Never</td>
                                        </tr>
                                    </table>
                                    <hr>
                                    <input type="hidden" id="modal_store_credit_contact_id" value="">
                                    <div class="form-group">
                                        <label><strong>Add Store Credit</strong></label>
                                        <select class="form-control" id="modal_store_credit_reason" style="margin-bottom:8px;">
                                            @include('contact.partials._store_credit_reason_options')
                                        </select>
                                        <div class="input-group">
                                            <input type="number" min="0" step="0.01" class="form-control" id="modal_store_credit_amount" placeholder="Amount">
                                            <span class="input-group-btn">
                                                <button type="button" class="btn btn-success" id="modal_add_store_credit_btn">
                                                    <i class="fa fa-plus-circle"></i> Add
                                                </button>
                                            </span>
                                        </div>
                                        <small class="text-muted">A reason is required. "Collection purchase with credit" opens the Buy From Customer form.</small>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="col-xs-12 col-md-6">
                            <div class="box box-success">
                                <div class="box-header">
                                    <h3 class="box-title">Gift Cards</h3>
                                </div>
                                <div class="box-body">
                                    <div id="modal_gift_cards_list">
                                        <p class="text-muted">No active gift cards</p>
                                    </div>
                                    <div style="margin-top: 10px;">
                                        <strong>Total Gift Card Balance:</strong> 
                                        <span class="text-success" id="modal_total_gift_card_balance">$0.00</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row" style="margin-top: 20px;">
                        <div class="col-md-12">
                            <div class="box box-primary">
                                <div class="box-header">
                                    <h3 class="box-title">Credit History <small id="modal_credit_history_summary"></small></h3>
                                </div>
                                <div class="box-body">
                                    <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                                        <table class="table table-striped table-hover" style="margin-bottom:0;">
                                            <thead>
                                                <tr>
                                                    <th>Date</th>
                                                    <th>What happened</th>
                                                    <th class="text-right">Amount</th>
                                                    <th class="text-right">Balance after</th>
                                                    <th>By</th>
                                                    <th>Note</th>
                                                </tr>
                                            </thead>
                                            <tbody id="modal_credit_history_list">
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted">No store credit history</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row" style="margin-top: 20px;">
                        <div class="col-md-12">
                            <div class="box box-info">
                                <div class="box-header">
                                    <h3 class="box-title">Purchase History <small id="modal_purchase_count">(0 purchases)</small></h3>
                                </div>
                                <div class="box-body">
                                    <div class="table-responsive" style="max-height: 500px; overflow-y: auto;">
                                        <table class="table table-striped table-hover">
                                            <thead>
                                                <tr>
                                                    <th>Invoice #</th>
                                                    <th>Date</th>
                                                    <th>Items</th>
                                                    <th>Amount</th>
                                                    <th>Status</th>
                                                    <th>Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody id="modal_all_purchases_list">
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted">No purchases found</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="row" style="margin-top: 20px;">
                        <div class="col-md-12">
                            <div class="box box-warning">
                                <div class="box-header">
                                    <h3 class="box-title">Pending Preorders <small id="modal_preorder_count">(0 preorders)</small></h3>
                                </div>
                                <div class="box-body">
                                    <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                                        <table class="table table-striped table-hover">
                                            <thead>
                                                <tr>
                                                    <th>Product</th>
                                                    <th>SKU</th>
                                                    <th>Quantity</th>
                                                    <th>Order Date</th>
                                                    <th>Expected Date</th>
                                                </tr>
                                            </thead>
                                            <tbody id="modal_preorders_list">
                                                <tr>
                                                    <td colspan="5" class="text-center text-muted">No pending preorders</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>


