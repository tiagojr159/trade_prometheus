-- Follow the 15-minute chart signal directly in an isolated paper account.
-- The PaperTrader closes this mode at the entry prediction target_time;
-- prediction_results is written afterwards by the evaluation task.
INSERT IGNORE INTO paper_trading_config
  (mode,enabled,initial_balance,allocation_pct,leverage,allow_short,avoid_volatile,
   fee_pct,slippage_pct,min_edge_pct,min_confidence,cooldown_minutes,reversal_policy,
   stop_loss_pct,take_profit_pct,max_position_minutes,stress_multiplier)
SELECT 'GRAPH_TRADE',1,100,allocation_pct,1,1,0,
       fee_pct,slippage_pct,0,min_confidence,0,'CLOSE_REVERSE',
       stop_loss_pct,take_profit_pct,15,stress_multiplier
FROM paper_trading_config
WHERE mode='PROMETHEUS';

INSERT IGNORE INTO paper_trading_v2_accounts (mode,initial_balance,cash_balance,peak_equity)
VALUES ('GRAPH_TRADE',100,100,100);

INSERT IGNORE INTO paper_trading_heartbeat (mode)
VALUES ('GRAPH_TRADE');
